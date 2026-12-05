import { Platform } from 'react-native';
import Constants from 'expo-constants';
import * as Device from 'expo-device';
import { api } from './api';

// Expo Go không hỗ trợ thông báo đẩy. Thư viện chỉ được nạp trong bản cài đặt riêng
// (development build hoặc bản phát hành) để app vẫn chạy bình thường trong Expo Go.
export const isExpoGo = Constants.executionEnvironment === 'storeClient';

let Notifications = null;
if (!isExpoGo) {
  try {
    Notifications = require('expo-notifications');
    Notifications.setNotificationHandler({
      handleNotification: async () => ({
        shouldShowBanner: true,
        shouldShowList: true,
        shouldPlaySound: true,
        shouldSetBadge: false,
      }),
    });
  } catch (e) {
    Notifications = null;
  }
}

/**
 * Xin quyền thông báo và gửi mã nhận thông báo lên máy chủ.
 * Trả về chuỗi mô tả trạng thái để hiển thị ở màn hình "Tôi".
 */
export async function registerForPush() {
  if (isExpoGo) return 'Không hỗ trợ trong Expo Go';
  if (!Notifications) return 'Chưa cài thư viện thông báo';
  if (!Device.isDevice) return 'Chỉ hoạt động trên điện thoại thật';

  try {
    if (Platform.OS === 'android') {
      await Notifications.setNotificationChannelAsync('default', {
        name: 'Thông báo',
        importance: Notifications.AndroidImportance.HIGH,
      });
    }

    let perm = await Notifications.getPermissionsAsync();
    if (!perm.granted) {
      perm = await Notifications.requestPermissionsAsync();
    }
    if (!perm.granted) return 'Bạn chưa cho phép thông báo';

    const projectId =
      (Constants.easConfig && Constants.easConfig.projectId) ||
      (Constants.expoConfig && Constants.expoConfig.extra && Constants.expoConfig.extra.eas && Constants.expoConfig.extra.eas.projectId);
    if (!projectId) return 'Thiếu mã dự án Expo (chạy "eas init")';

    const result = await Notifications.getExpoPushTokenAsync({ projectId });
    await api('push_token.php', { method: 'POST', body: { push_token: result.data, platform: Platform.OS } });
    return 'Đang bật';
  } catch (e) {
    return 'Chưa đăng ký được: ' + (e && e.message ? e.message : 'lỗi không rõ');
  }
}

/** Gọi callback khi người dùng bấm vào một thông báo. Trả về hàm hủy đăng ký. */
export function onNotificationTap(callback) {
  if (!Notifications) return () => {};
  const sub = Notifications.addNotificationResponseReceivedListener(() => callback());
  return () => sub.remove();
}

/** Gọi callback khi có thông báo tới lúc app đang mở. */
export function onNotificationReceived(callback) {
  if (!Notifications) return () => {};
  const sub = Notifications.addNotificationReceivedListener(() => callback());
  return () => sub.remove();
}
