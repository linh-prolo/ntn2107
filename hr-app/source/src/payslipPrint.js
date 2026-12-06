import * as Print from 'expo-print';
import { fmtDate, fmtMoney, fmtNumber } from './format';

function esc(value) {
  return String(value === null || value === undefined ? '' : value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function row(label, value, bold) {
  const style = bold ? ' style="font-weight:700"' : '';
  return '<tr' + style + '><td>' + esc(label) + '</td><td class="r">' + esc(value) + '</td></tr>';
}

export function buildPayslipHtml(slip, user) {
  const sections = slip.sections
    .filter((s) => s.lines.length > 0)
    .map((s) => {
      const sign = s.title === 'Khấu trừ' ? '-' : '';
      return (
        '<h3>' + esc(s.title) + '</h3><table>' +
        s.lines.map((l) => row(l.label, sign + fmtMoney(l.amount))).join('') +
        '</table>'
      );
    })
    .join('');

  return (
    '<!DOCTYPE html><html><head><meta charset="utf-8">' +
    '<meta name="viewport" content="width=device-width, initial-scale=1">' +
    '<style>' +
    'body{font-family:-apple-system,Helvetica,Arial,sans-serif;color:#111;padding:24px;font-size:13px}' +
    'h1{font-size:20px;text-align:center;margin:0 0 4px}' +
    '.sub{text-align:center;color:#555;margin-bottom:16px}' +
    'h3{font-size:14px;margin:16px 0 6px;border-bottom:1px solid #999;padding-bottom:3px}' +
    'table{width:100%;border-collapse:collapse}' +
    'td{padding:5px 2px;border-bottom:1px solid #e5e5e5}' +
    'td.r{text-align:right;white-space:nowrap}' +
    '.net{margin-top:18px;padding:12px;border:2px solid #111;font-size:16px;font-weight:700;display:flex;justify-content:space-between}' +
    '.note{margin-top:12px;color:#555}' +
    '</style></head><body>' +
    '<h1>PHIẾU LƯƠNG THÁNG ' + esc(slip.period_month) + '/' + esc(slip.period_year) + '</h1>' +
    '<div class="sub">Kỳ lương: ' + esc(fmtDate(slip.period_from)) + ' – ' + esc(fmtDate(slip.period_to)) + '</div>' +
    '<h3>Nhân viên</h3><table>' +
    row('Họ và tên', user.full_name) +
    row('Mã nhân viên', user.employee_code) +
    row('Phòng ban', user.department_name || '') +
    '</table>' +
    '<h3>Ngày công</h3><table>' +
    row('Ngày công thực tế / chuẩn', fmtNumber(slip.workdays.actual) + ' / ' + slip.workdays.standard) +
    row('Nghỉ phép hưởng lương', fmtNumber(slip.workdays.paid_leave)) +
    row('Tổng ngày tính lương', fmtNumber(slip.workdays.total_paid), true) +
    '</table>' +
    sections +
    '<h3>Tổng hợp</h3><table>' +
    row('Tổng thu nhập (gross)', fmtMoney(slip.gross_salary), true) +
    '</table>' +
    '<div class="net"><span>THỰC NHẬN</span><span>' + esc(fmtMoney(slip.net_salary)) + '</span></div>' +
    (slip.remark ? '<div class="note">Ghi chú: ' + esc(slip.remark) + '</div>' : '') +
    '</body></html>'
  );
}

/** Mở hộp thoại in của điện thoại (có thể chọn lưu thành PDF). */
export async function printPayslip(slip, user) {
  await Print.printAsync({ html: buildPayslipHtml(slip, user) });
}
