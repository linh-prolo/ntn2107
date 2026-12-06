import * as Print from 'expo-print';
import { apiHtml } from './api';

/**
 * Tải phiếu lương chi tiết (cùng mẫu với bản in trên web) của kỳ lương đã chọn
 * rồi mở hộp thoại in của điện thoại. Từ hộp thoại này có thể xem trước, in hoặc lưu PDF.
 */
export async function printPayslip(periodId) {
  const html = await apiHtml('payslip_print.php', { period_id: periodId });
  await Print.printAsync({ html });
}
