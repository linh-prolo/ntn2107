import * as Print from 'expo-print';
import { apiHtml } from './api';

/** Tải trang phiếu lương chi tiết (cùng mẫu với slip_print.php trên web) của một kỳ lương. */
export function fetchPayslipHtml(periodId) {
  return apiHtml('payslip_print.php', { period_id: periodId });
}

/**
 * Chỉnh trang phiếu lương khổ A4 cho vừa màn hình điện thoại: ẩn thanh nút của bản web,
 * thu trang về bề rộng 520px và cho phép phóng to bằng hai ngón tay.
 */
export function toPhoneHtml(html) {
  const viewport = '<meta name="viewport" content="width=520, user-scalable=yes, maximum-scale=4">';
  const style =
    '<style>' +
    '.toolbar{display:none!important}' +
    'html,body{margin:0!important;padding:0!important;background:#fff!important}' +
    '.page{width:520px!important;max-width:520px!important;margin:0!important;padding:12px!important;box-shadow:none!important;min-height:0!important}' +
    '</style>';
  let out = /<meta name="viewport"[^>]*>/i.test(html)
    ? html.replace(/<meta name="viewport"[^>]*>/i, viewport)
    : html.replace(/<head>/i, '<head>' + viewport);
  out = out.replace(/<\/head>/i, style + '</head>');
  return out;
}

/** Mở hộp thoại in của điện thoại với bản A4 gốc (có thể lưu thành PDF). */
export async function printPayslipHtml(html) {
  await Print.printAsync({ html });
}
