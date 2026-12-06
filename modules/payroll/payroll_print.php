<?php
/**
 * Bản in bảng lương chi tiết của cả kỳ: mỗi nhân viên một dòng, đầy đủ các khoản
 * thu nhập và khấu trừ, có dòng tổng cộng và phần ký tên. Khổ giấy A3 hoặc A4 ngang.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/config/database.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/config/auth.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/erp/config/functions.php';
requireRole('director', 'accountant');

$pdo      = getDBConnection();
$periodId = (int)($_GET['period_id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
$stmt->execute([$periodId]);
$period = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$period) {
    http_response_code(404);
    exit('Kỳ lương không tồn tại.');
}

$stmt = $pdo->prepare("
    SELECT ps.*, u.full_name, u.employee_code, d.name AS department_name
    FROM payroll_slips ps
    JOIN users u ON ps.user_id = u.id
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE ps.period_id = ?
    ORDER BY CAST(u.employee_code AS UNSIGNED), u.employee_code
");
$stmt->execute([$periodId]);
$slips = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Nhóm cột => [nhãn cột => tên trường trong payroll_slips]
$groups = [
    'Lương' => [
        'Lương CB'        => 'basic_salary',
        'Lương thực nhận' => 'basic_salary_received',
    ],
    'Tăng ca' => [
        'Thường'  => 'ot_weekday_amount',
        'CN'      => 'ot_weekend_amount',
        'Lễ'      => 'ot_holiday_amount',
        'Đêm TT'  => 'ot_night_weekday_amount',
        'Đêm CN'  => 'ot_night_weekend_amount',
        'Đêm lễ'  => 'ot_night_holiday_amount',
    ],
    'Trợ cấp' => [
        'Ăn uống'    => 'meal_received',
        'Trang phục' => 'clothes_received',
        'Điện thoại' => 'phone_received',
        'Đi lại'     => 'transport_received',
        'Nhà ở'      => 'housing_received',
        'Ăn ca OT'   => 'ot_meal_bonus',
    ],
    'Phụ cấp & thưởng' => [
        'Trách nhiệm'  => 'responsibility_allowance_received',
        'Thâm niên'    => 'seniority_allowance_received',
        'Hiệu quả'     => 'performance_bonus',
        'Chuyên cần'   => 'attendance_bonus',
        'Phụ trội đêm' => 'night_shift_bonus',
        'Thưởng KPI'   => 'kpi_bonus',
        'Thưởng khác'  => 'other_bonus',
        'TN khác'      => 'other_income',
    ],
    'Khấu trừ' => [
        'BHXH'        => 'si_employee',
        'Thuế TNCN'   => 'pit_amount',
        'Trễ / sớm'   => 'late_deduction',
        'Trừ KPI'     => 'kpi_deduction',
        'Trừ ăn OT'   => 'ot_meal_deduction',
        'Tạm ứng'     => 'advance_payment',
    ],
];

// Bỏ các cột mà cả kỳ không ai phát sinh để bảng gọn hơn.
foreach ($groups as $gName => $cols) {
    foreach ($cols as $label => $field) {
        $has = false;
        foreach ($slips as $s) {
            if ((float)($s[$field] ?? 0) != 0.0) { $has = true; break; }
        }
        if (!$has) unset($groups[$gName][$label]);
    }
    if (!$groups[$gName]) unset($groups[$gName]);
}

$money = static fn($v): string => ((float)$v == 0.0) ? '' : number_format((float)$v, 0, ',', '.');
$days  = static fn($v): string => rtrim(rtrim(number_format((float)$v, 1, ',', '.'), '0'), ',');

$totals = [];
foreach ($groups as $cols) {
    foreach ($cols as $field) {
        $totals[$field] = array_sum(array_map(static fn($s) => (float)($s[$field] ?? 0), $slips));
    }
}
$totalGross = array_sum(array_map(static fn($s) => (float)$s['gross_salary'], $slips));
$totalNet   = array_sum(array_map(static fn($s) => (float)$s['net_salary'], $slips));

$statusLabels = ['draft' => 'Nháp', 'submitted' => 'Chờ duyệt', 'approved' => 'Đã duyệt', 'locked' => 'Đã khóa'];
$title = 'Bảng lương chi tiết tháng ' . (int)$period['period_month'] . '/' . (int)$period['period_year'];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<title><?= e($title) ?></title>
<style id="pageStyle">@page { size: A3 landscape; margin: 8mm; }</style>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, 'Helvetica Neue', sans-serif; color: #111; margin: 0; padding: 12px; font-size: 9px; }
    body.a4 { font-size: 6.5px; }
    .toolbar { display: flex; gap: 8px; align-items: center; margin-bottom: 12px; font-size: 13px; }
    .toolbar button, .toolbar select { font-size: 13px; padding: 6px 12px; }
    .toolbar button { background: #1565c0; color: #fff; border: 0; border-radius: 4px; cursor: pointer; }
    h1 { text-align: center; font-size: 1.8em; margin: 0 0 2px; text-transform: uppercase; }
    .sub { text-align: center; margin-bottom: 8px; font-size: 1.1em; color: #444; }
    table { border-collapse: collapse; width: 100%; }
    th, td { border: 1px solid #555; padding: 2px 3px; }
    th { background: #e9eef5; text-align: center; font-weight: 700; }
    td.num { text-align: right; white-space: nowrap; }
    td.ctr { text-align: center; }
    td.name { white-space: nowrap; }
    tr.total td { font-weight: 700; background: #f3f3f3; }
    td.net { font-weight: 700; }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    .sign { display: flex; justify-content: space-around; margin-top: 24px; text-align: center; font-size: 1.2em; page-break-inside: avoid; }
    .sign div { width: 30%; }
    .sign .space { height: 60px; }
    @media print {
        .toolbar { display: none; }
        body { padding: 0; }
        th, tr.total td { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>
</head>
<body>
<div class="toolbar">
    <button onclick="window.print()">🖨️ In / Lưu PDF</button>
    <label>Khổ giấy:
        <select id="paper" onchange="setPaper(this.value)">
            <option value="A3">A3 ngang (chữ to, dễ đọc)</option>
            <option value="A4">A4 ngang (chữ nhỏ)</option>
        </select>
    </label>
    <span style="color:#666">Các cột không phát sinh trong kỳ được ẩn tự động.</span>
</div>

<h1><?= e($title) ?></h1>
<div class="sub">
    Kỳ lương: <?= e(formatDate($period['period_from'])) ?> – <?= e(formatDate($period['period_to'])) ?>
    &nbsp;·&nbsp; Trạng thái: <?= e($statusLabels[$period['status']] ?? $period['status']) ?>
    &nbsp;·&nbsp; Số nhân viên: <?= count($slips) ?>
</div>

<table>
    <thead>
        <tr>
            <th rowspan="2">STT</th>
            <th rowspan="2">Mã NV</th>
            <th rowspan="2">Họ và tên</th>
            <th rowspan="2">Phòng ban</th>
            <th colspan="3">Ngày công</th>
            <?php foreach ($groups as $gName => $cols): ?>
            <th colspan="<?= count($cols) ?>"><?= e($gName) ?></th>
            <?php endforeach; ?>
            <th rowspan="2">Tổng thu nhập</th>
            <th rowspan="2">Thực nhận</th>
            <th rowspan="2">Ký nhận</th>
        </tr>
        <tr>
            <th>Thực tế</th>
            <th>Phép</th>
            <th>Tính lương</th>
            <?php foreach ($groups as $cols): foreach ($cols as $label => $field): ?>
            <th><?= e($label) ?></th>
            <?php endforeach; endforeach; ?>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($slips as $i => $s): ?>
        <tr>
            <td class="ctr"><?= $i + 1 ?></td>
            <td class="ctr"><?= e($s['employee_code'] ?? '') ?></td>
            <td class="name"><?= e($s['full_name']) ?></td>
            <td class="name"><?= e($s['department_name'] ?? '') ?></td>
            <td class="ctr"><?= $days($s['actual_workdays']) ?></td>
            <td class="ctr"><?= $days($s['paid_leave_days']) ?></td>
            <td class="ctr"><?= $days($s['total_paid_days']) ?></td>
            <?php foreach ($groups as $cols): foreach ($cols as $field): ?>
            <td class="num"><?= $money($s[$field] ?? 0) ?></td>
            <?php endforeach; endforeach; ?>
            <td class="num"><?= $money($s['gross_salary']) ?></td>
            <td class="num net"><?= $money($s['net_salary']) ?></td>
            <td style="min-width:5em"></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$slips): ?>
        <tr><td colspan="99" class="ctr">Kỳ lương chưa có phiếu lương nào.</td></tr>
        <?php endif; ?>
        <tr class="total">
            <td colspan="7" class="ctr">TỔNG CỘNG</td>
            <?php foreach ($groups as $cols): foreach ($cols as $field): ?>
            <td class="num"><?= $money($totals[$field]) ?></td>
            <?php endforeach; endforeach; ?>
            <td class="num"><?= $money($totalGross) ?></td>
            <td class="num"><?= $money($totalNet) ?></td>
            <td></td>
        </tr>
    </tbody>
</table>

<div class="sign">
    <div><strong>Người lập biểu</strong><div class="space"></div>(Ký, ghi rõ họ tên)</div>
    <div><strong>Kế toán</strong><div class="space"></div>(Ký, ghi rõ họ tên)</div>
    <div>Ngày ..... tháng ..... năm .......<br><strong>Giám đốc</strong><div class="space" style="height:46px"></div>(Ký, đóng dấu)</div>
</div>

<script>
function setPaper(size) {
    document.getElementById('pageStyle').textContent = '@page { size: ' + size + ' landscape; margin: 8mm; }';
    document.body.classList.toggle('a4', size === 'A4');
}
</script>
</body>
</html>
