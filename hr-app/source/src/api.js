import * as SecureStore from 'expo-secure-store';
import { REQUEST_TIMEOUT_MS } from './config';

const KEY_SERVER = 'ntn_server_url';
const KEY_TOKEN = 'ntn_auth_token';
const KEY_DEVICE = 'ntn_device_id';

let serverUrl = '';
let token = '';
let onUnauthorized = null;

export class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.status = status;
  }
}

export function setUnauthorizedHandler(fn) {
  onUnauthorized = fn;
}

export function normalizeServerUrl(raw) {
  let url = (raw || '').trim().replace(/\/+$/, '');
  if (url && !/^https?:\/\//i.test(url)) {
    url = 'http://' + url;
  }
  return url;
}

/** Đọc địa chỉ máy chủ và token đã lưu. Trả về { serverUrl, hasToken }. */
export async function loadSession() {
  serverUrl = (await SecureStore.getItemAsync(KEY_SERVER)) || '';
  token = (await SecureStore.getItemAsync(KEY_TOKEN)) || '';
  return { serverUrl, hasToken: !!token };
}

export async function saveServerUrl(url) {
  serverUrl = normalizeServerUrl(url);
  await SecureStore.setItemAsync(KEY_SERVER, serverUrl);
}

export async function saveToken(value) {
  token = value || '';
  if (token) {
    await SecureStore.setItemAsync(KEY_TOKEN, token);
  } else {
    await SecureStore.deleteItemAsync(KEY_TOKEN);
  }
}

/** Mã thiết bị cố định (64 ký tự hex), dùng để phát hiện chấm công hộ. */
export async function getDeviceId() {
  let id = await SecureStore.getItemAsync(KEY_DEVICE);
  if (!id || !/^[0-9a-f]{64}$/.test(id)) {
    id = '';
    for (let i = 0; i < 64; i++) {
      id += Math.floor(Math.random() * 16).toString(16);
    }
    await SecureStore.setItemAsync(KEY_DEVICE, id);
  }
  return id;
}

/**
 * Gọi API của ERP. path ví dụ "attendance.php".
 * Trả về phần "data" của phản hồi, hoặc ném ApiError kèm thông báo tiếng Việt.
 */
export async function api(path, options = {}) {
  const { method = 'GET', body, query, timeout = REQUEST_TIMEOUT_MS } = options;
  if (!serverUrl) {
    throw new ApiError('Chưa cấu hình địa chỉ máy chủ.', 0);
  }

  let url = serverUrl + '/api/mobile/' + path;
  if (query) {
    const qs = Object.keys(query)
      .filter((k) => query[k] !== undefined && query[k] !== null)
      .map((k) => encodeURIComponent(k) + '=' + encodeURIComponent(String(query[k])))
      .join('&');
    if (qs) url += '?' + qs;
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeout);

  let response;
  try {
    response = await fetch(url, {
      method,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(token ? { 'X-Auth-Token': token } : {}),
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
      signal: controller.signal,
    });
  } catch (e) {
    throw new ApiError('Không kết nối được máy chủ. Kiểm tra mạng và địa chỉ máy chủ.', 0);
  } finally {
    clearTimeout(timer);
  }

  let json = null;
  try {
    json = await response.json();
  } catch (e) {
    throw new ApiError('Máy chủ trả về dữ liệu không hợp lệ (mã ' + response.status + ').', response.status);
  }

  if (response.status === 401 && token && onUnauthorized) {
    onUnauthorized();
  }
  if (!json || json.ok !== true) {
    throw new ApiError((json && json.msg) || 'Có lỗi xảy ra. Vui lòng thử lại.', response.status);
  }
  return json.data;
}

/**
 * Tải một trang HTML từ API (ví dụ phiếu lương chi tiết để in).
 * Nếu máy chủ trả JSON báo lỗi thì ném ApiError kèm thông báo đó.
 */
export async function apiHtml(path, query) {
  if (!serverUrl) {
    throw new ApiError('Chưa cấu hình địa chỉ máy chủ.', 0);
  }
  let url = serverUrl + '/api/mobile/' + path;
  if (query) {
    const qs = Object.keys(query)
      .map((k) => encodeURIComponent(k) + '=' + encodeURIComponent(String(query[k])))
      .join('&');
    if (qs) url += '?' + qs;
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
  let response;
  let text;
  try {
    response = await fetch(url, {
      headers: { Accept: 'text/html', ...(token ? { 'X-Auth-Token': token } : {}) },
      signal: controller.signal,
    });
    text = await response.text();
  } catch (e) {
    throw new ApiError('Không kết nối được máy chủ. Kiểm tra mạng và địa chỉ máy chủ.', 0);
  } finally {
    clearTimeout(timer);
  }

  if (response.status === 401 && token && onUnauthorized) {
    onUnauthorized();
  }
  if (!response.ok || text.trim().charAt(0) === '{') {
    let msg = 'Không tải được dữ liệu (mã ' + response.status + ').';
    try {
      const json = JSON.parse(text);
      if (json && json.msg) msg = json.msg;
    } catch (e) {
      // Giữ thông báo mặc định.
    }
    throw new ApiError(msg, response.status);
  }
  return text;
}
