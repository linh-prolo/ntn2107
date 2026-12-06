// Các hàm định dạng. Chuỗi ngày giờ từ máy chủ có dạng "YYYY-MM-DD HH:MM:SS"
// nên được cắt chuỗi trực tiếp thay vì dùng Date.parse (không ổn định giữa các máy).

export function pad2(n) {
  return n < 10 ? '0' + n : '' + n;
}

/** "2026-12-06" -> "06/12/2026" */
export function fmtDate(s) {
  if (!s || s.length < 10) return '';
  return s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4);
}

/** "2026-12-06 07:31:00" -> "07:31" */
export function fmtTime(s) {
  if (!s || s.length < 16) return '--:--';
  return s.slice(11, 16);
}

/** "2026-12-06 07:31:00" -> "06/12 07:31" */
export function fmtDateTimeShort(s) {
  if (!s || s.length < 16) return '';
  return s.slice(8, 10) + '/' + s.slice(5, 7) + ' ' + s.slice(11, 16);
}

export function fmtMoney(n) {
  const v = Math.round(Number(n) || 0);
  const sign = v < 0 ? '-' : '';
  return sign + String(Math.abs(v)).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' ₫';
}

export function fmtNumber(n) {
  const v = Number(n) || 0;
  return Number.isInteger(v) ? String(v) : String(Math.round(v * 100) / 100).replace('.', ',');
}

/** Date -> "YYYY-MM-DD" theo giờ máy */
export function toYmd(d) {
  return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
}

/** "YYYY-MM-DD" -> Date (giữa trưa, tránh lệch ngày do múi giờ) */
export function fromYmd(s) {
  return new Date(Number(s.slice(0, 4)), Number(s.slice(5, 7)) - 1, Number(s.slice(8, 10)), 12, 0, 0);
}

export function addDays(ymd, delta) {
  const d = fromYmd(ymd);
  d.setDate(d.getDate() + delta);
  return toYmd(d);
}

const WEEKDAYS = ['Chủ nhật', 'Thứ 2', 'Thứ 3', 'Thứ 4', 'Thứ 5', 'Thứ 6', 'Thứ 7'];

export function weekdayName(ymd) {
  return WEEKDAYS[fromYmd(ymd).getDay()];
}

export const LEAVE_TYPES = [
  { value: 'annual', label: 'Phép năm' },
  { value: 'sick', label: 'Nghỉ ốm' },
  { value: 'unpaid', label: 'Không lương' },
  { value: 'other', label: 'Khác' },
];

export const OT_TYPES = [
  { value: 'weekday', label: 'Ngày thường' },
  { value: 'weekend', label: 'Cuối tuần' },
  { value: 'holiday', label: 'Ngày lễ' },
  { value: 'night_weekday', label: 'Đêm thường' },
  { value: 'night_weekend', label: 'Đêm cuối tuần' },
  { value: 'night_holiday', label: 'Đêm ngày lễ' },
];

export function labelOf(list, value) {
  const found = list.find((x) => x.value === value);
  return found ? found.label : value;
}

export const STATUS = {
  pending: { label: 'Chờ duyệt', tone: 'warning' },
  approved: { label: 'Đã duyệt', tone: 'success' },
  rejected: { label: 'Từ chối', tone: 'danger' },
};
