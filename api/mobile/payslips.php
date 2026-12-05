<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
$pdo  = getDBConnection();

// Chỉ trả phiếu lương của chính người dùng, thuộc kỳ đã duyệt hoặc đã khóa.
$st = $pdo->prepare("
    SELECT ps.*, pp.period_month, pp.period_year, pp.period_from, pp.period_to
    FROM payroll_slips ps
    JOIN payroll_periods pp ON ps.period_id = pp.id
    WHERE ps.user_id = ? AND pp.status IN ('approved', 'locked')
    ORDER BY pp.period_year DESC, pp.period_month DESC
    LIMIT 36
");
$st->execute([$user['id']]);
$slips = $st->fetchAll(PDO::FETCH_ASSOC);

$periodId = (int)($_GET['period_id'] ?? 0);
if ($periodId <= 0) {
    mOk(['items' => array_map(static fn(array $s): array => [
        'period_id'    => (int)$s['period_id'],
        'period_month' => (int)$s['period_month'],
        'period_year'  => (int)$s['period_year'],
        'period_from'  => $s['period_from'],
        'period_to'    => $s['period_to'],
        'net_salary'   => (float)$s['net_salary'],
    ], $slips)]);
}

$s = null;
foreach ($slips as $row) {
    if ((int)$row['period_id'] === $periodId) {
        $s = $row;
        break;
    }
}
if (!$s) {
    mFail('Không tìm thấy phiếu lương.', 404);
}

$lines = static function (array $map) use ($s): array {
    $out = [];
    foreach ($map as $label => $field) {
        $val = (float)($s[$field] ?? 0);
        if ($val != 0.0) {
            $out[] = ['label' => $label, 'amount' => $val];
        }
    }
    return $out;
};

mOk([
    'period_id'    => (int)$s['period_id'],
    'period_month' => (int)$s['period_month'],
    'period_year'  => (int)$s['period_year'],
    'period_from'  => $s['period_from'],
    'period_to'    => $s['period_to'],
    'workdays'     => [
        'actual'      => (float)$s['actual_workdays'],
        'standard'    => (int)$s['working_days_standard'],
        'paid_leave'  => (float)$s['paid_leave_days'],
        'total_paid'  => (float)$s['total_paid_days'],
    ],
    'sections' => [
        ['title' => 'Lương', 'lines' => $lines([
            'Lương cơ bản'           => 'basic_salary',
            'Lương cơ bản thực nhận' => 'basic_salary_received',
        ])],
        ['title' => 'Trợ cấp & thưởng', 'lines' => $lines([
            'Ăn uống'           => 'meal_received',
            'May mặc'           => 'clothes_received',
            'Điện thoại'        => 'phone_received',
            'Xăng xe'           => 'transport_received',
            'Nhà ở'             => 'housing_received',
            'PC trách nhiệm'    => 'responsibility_allowance_received',
            'PC thâm niên'      => 'seniority_allowance_received',
            'Thưởng hiệu suất'  => 'performance_bonus',
            'Thưởng chuyên cần' => 'attendance_bonus',
            'Phụ trội làm đêm'  => 'night_shift_bonus',
            'Thưởng KPI'        => 'kpi_bonus',
            'Ăn ca OT'          => 'ot_meal_bonus',
            'Thu nhập khác'     => 'other_income',
        ])],
        ['title' => 'Tăng ca', 'lines' => $lines([
            'OT ngày thường'    => 'ot_weekday_amount',
            'OT cuối tuần'      => 'ot_weekend_amount',
            'OT ngày lễ'        => 'ot_holiday_amount',
            'OT đêm thường'     => 'ot_night_weekday_amount',
            'OT đêm cuối tuần'  => 'ot_night_weekend_amount',
            'OT đêm ngày lễ'    => 'ot_night_holiday_amount',
        ])],
        ['title' => 'Khấu trừ', 'lines' => $lines([
            'BHXH nhân viên'       => 'si_employee',
            'Thuế TNCN'            => 'pit_amount',
            'Trừ đi muộn / về sớm' => 'late_deduction',
            'Trừ KPI'              => 'kpi_deduction',
            'Trừ ăn ca OT'         => 'ot_meal_deduction',
            'Ứng trước'            => 'advance_payment',
        ])],
    ],
    'gross_salary' => (float)$s['gross_salary'],
    'net_salary'   => (float)$s['net_salary'],
    'remark'       => $s['remark'],
]);
