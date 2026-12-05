<?php

class PayrollEngine

{

    private PDO $pdo;

    public static function calculateAdjustedFields(array $data, array $slip): array
    {
        $keepFields = array_flip([
            'other_income', 'adjustment', 'other_bonus',
            'advance_payment', 'remark', 'performance_bonus',
            'annual_leave_payout', 'pit_adjustment', 'manually_adjusted',
        ]);
        $autoFields = array_diff_key($data, $keepFields);
        // Thay giá trị engine bằng khoản tay, không cộng trùng các khoản đã có trong gross.
        $mergedSlip = array_replace($data, array_intersect_key($slip, $keepFields));

        return array_replace($autoFields, self::calculateSlipTotals($mergedSlip));
    }

    public static function calculateSlipTotals(array $slip): array
    {
        $gross = 0;
        foreach ([
            'basic_salary_received', 'meal_received', 'clothes_received',
            'phone_received', 'transport_received', 'housing_received',
            'responsibility_allowance_received', 'seniority_allowance_received',
            'night_shift_bonus', 'attendance_bonus', 'total_ot_amount',
            'ot_meal_bonus', 'kpi_bonus', 'annual_leave_payout',
            'other_income', 'performance_bonus', 'other_bonus', 'adjustment',
        ] as $field) {
            $gross += (float)($slip[$field] ?? 0);
        }

        $net = $gross;
        foreach ([
            'si_employee', 'pit_amount', 'pit_adjustment',
            'late_deduction', 'kpi_deduction', 'ot_meal_deduction', 'advance_payment',
        ] as $field) {
            $net -= (float)($slip[$field] ?? 0);
        }
        $net = max(0, round($net));

        return [
            'gross_salary' => round($gross),
            'net_salary' => $net,
            'bank_transfer' => $net,
        ];
    }



    const OT_WEEKDAY       = 1.5;
    const OT_WEEKEND       = 2.0;
    const OT_HOLIDAY       = 3.0;
    const OT_NIGHT         = 1.30; // Backward compat
    const OT_NIGHT_WEEKDAY = 2.1;  // OT đêm ngày thường
    const OT_NIGHT_WEEKEND = 2.7;  // OT đêm cuối tuần
    const OT_NIGHT_HOLIDAY = 3.9;  // OT đêm ngày lễ

    const NIGHT_SHIFT_MULTIPLIER = 0.30; // 30% phụ trội đêm trên lương cơ bản thực nhận


    const OT_MEAL_ALLOWANCE        = 30_000; // Trợ cấp ăn ca OT: 30.000đ/ngày OT ≥3h, chỉ áp dụng ngày thường (không CN, không lễ)

    const OT_MEAL_MIN_HOURS        = 3.0;    // OT từ 3h/ngày mới được ăn ca



    // Biểu thuế 5 bậc theo Luật Thuế TNCN số 109/2025/QH15, áp dụng từ kỳ tính thuế 2026.
    const PIT_BRACKETS_2026 = [
        [10_000_000,  0.05],
        [30_000_000,  0.10],
        [60_000_000,  0.20],
        [100_000_000, 0.30],
        [PHP_INT_MAX, 0.35],
    ];

    // Biểu thuế 7 bậc cũ, giữ lại để tính lại các kỳ lương đến hết năm 2025.
    const PIT_BRACKETS = [

        [5_000_000,   0.05],

        [10_000_000,  0.10],

        [18_000_000,  0.15],

        [32_000_000,  0.20],

        [52_000_000,  0.25],

        [80_000_000,  0.30],

        [PHP_INT_MAX, 0.35],

    ];



    const SI_EMPLOYEE_RATE    = 0.105;

    const SI_COMPANY_RATE     = 0.215;

    const PERSONAL_DEDUCTION  = 15_500_000;

    const DEPENDANT_DEDUCTION = 6_200_000;

    const LATE_GRACE_MINUTES  = 5;

    const LATE_BLOCK_MINUTES  = 30;

    const WORK_HOURS_PER_DAY  = 8;

    const RESIGNATION_PIT_RATE = 0.10; // Thuế TNCN 10% khi có ngày nghỉ việc



    public function __construct(PDO $pdo)

    {

        $this->pdo = $pdo;

    }



    public function calcWorkingDays(string $from, string $to, ?string $resignationDate = null): int

    {

        if ($resignationDate && $resignationDate < $from) return 0;

        $to = $resignationDate && $resignationDate < $to ? $resignationDate : $to;

        $count   = 0;

        $current = new DateTime($from);

        $end     = new DateTime($to);

        while ($current <= $end) {

            if ((int)$current->format('N') !== 7) $count++;

            $current->modify('+1 day');

        }

        return $count;

    }



    public function calculate(int $periodId, int $userId): array

    {

        $period  = $this->getPeriod($periodId);

        $profile = $this->getProfile($userId);
        $isLumpSum = (int)($profile['is_lump_sum'] ?? 0) === 1;

        $salary  = $this->getSalaryComponents($userId);



        if (empty($period)) {

            throw new \RuntimeException("Không tìm thấy kỳ lương #$periodId");

        }



        // ── Khoản cố định theo code ───────────────────────────────────

        $basicSalary    = (int)($salary['basic']            ?? 0);

        $mealAllow      = (int)($salary['meal']             ?? 0);

        $clothesAllow   = (int)($salary['clothes']          ?? 0);

        $phoneAllow     = (int)($salary['phone']            ?? 0);

        $transportAllow = (int)($salary['transport']        ?? 0);

        $housingAllow   = (int)($salary['housing']          ?? 0); // ✅ Trợ cấp nhà ở

        $performBonus   = (int)($salary['performance']      ?? 0);

        $attendBonus    = (int)($salary['attendance_bonus'] ?? 0);



        $totalSalaryNoAttend = 0;

        foreach ($salary['all_components'] as $comp) {

            if ($comp['component_code'] === 'attendance_bonus') continue;

            if (in_array($comp['component_type'], ['earning', 'bonus']))

                $totalSalaryNoAttend += (int)$comp['amount'];

        }



        $hasResignation = !empty($profile['resignation_date']);
        $employmentFrom = max($period['period_from'], $profile['date_joined'] ?? $period['period_from']);
        $employmentTo   = min($period['period_to'], $hasResignation ? $profile['resignation_date'] : $period['period_to']);
        $hasActivePeriod = $employmentFrom <= $employmentTo;
        $workingDays = $this->calcWorkingDays($period['period_from'], $period['period_to']);
        $employmentDays = $hasActivePeriod
            ? $this->calcWorkingDays($employmentFrom, $employmentTo)
            : 0;



        $salaryPerDay  = $workingDays > 0 ? round($totalSalaryNoAttend / $workingDays) : 0;

        $totalPerHour  = round($salaryPerDay / self::WORK_HOURS_PER_DAY);


        // Lương 1h = (Lương cơ bản + PC Trách nhiệm + PC Thâm niên) / ngày công chuẩn / 8
        $responsibilityAllow = (int)($salary['responsibility'] ?? 0);
        $seniorityAllow      = (int)($salary['seniority']      ?? 0);
        $otBase              = $basicSalary + $responsibilityAllow + $seniorityAllow;
        $basicPerDay         = $workingDays > 0 ? round($otBase / $workingDays) : 0;
        $salaryPerHour       = round($basicPerDay / self::WORK_HOURS_PER_DAY);


        // ── Dữ liệu chấm công / nghỉ phép / OT ───────────────────────

        $att = $hasActivePeriod
            ? $this->getAttendanceData($userId, $employmentFrom, $employmentTo, !$hasResignation)
            : $this->emptyAttendance();
        $lv  = $hasActivePeriod
            ? $this->getLeaveData($userId, $employmentFrom, $employmentTo)
            : $this->emptyLeave();
        $ot  = $hasActivePeriod
            ? $this->getOTData($userId, $employmentFrom, $employmentTo)
            : $this->emptyOT();



        $actualWorkdays     = (float)($att['actual_workdays']      ?? 0);

        $paidLeaveDays      = (float)($lv['paid_leave_days']        ?? 0);

        $otherPaidLeaveDays = (float)($lv['other_paid_leave_days']  ?? 0);

        $holidayPaidDays    = !$hasResignation && $hasActivePeriod
            ? $this->calcHolidayPaidDays($employmentFrom, $employmentTo)
            : 0;

        $unpaidLeaveDays    = (float)($lv['unpaid_leave_days']      ?? 0);



        $totalLateMinutes  = (float)($att['total_late_minutes']  ?? 0);

        $totalEarlyMinutes = (float)($att['total_early_minutes'] ?? 0);

        $lateMinutes       = $totalLateMinutes + $totalEarlyMinutes;



        $otWeekdayHours      = (float)($ot['ot_weekday_hours']       ?? 0);
        $otWeekendHours      = (float)($ot['ot_weekend_hours']       ?? 0);
        $otHolidayHours      = (float)($ot['ot_holiday_hours']       ?? 0);
        $otNightHours        = (float)($ot['ot_night_hours']         ?? 0); // backward compat
        $otNightWeekdayHours = (float)($ot['ot_night_weekday_hours'] ?? 0);
        $otNightWeekendHours = (float)($ot['ot_night_weekend_hours'] ?? 0);
        $otNightHolidayHours = (float)($ot['ot_night_holiday_hours'] ?? 0);


        // Số phút bị tính phạt sau khi đã miễn theo từng ngày.
        $chargeableMinutes = isset($att['chargeable_late_early_minutes'])
            ? (float)$att['chargeable_late_early_minutes']
            : max(0.0, $lateMinutes - self::LATE_GRACE_MINUTES);

        $isLateWarning   = ($chargeableMinutes > 0);

        $lateWarningNote = (string)($att['late_early_dates'] ?? '');



        $totalPaidDays = $actualWorkdays + $paidLeaveDays + $holidayPaidDays;

        if ($isLumpSum) {
            $totalPaidDays     = $employmentDays;
            $totalLateMinutes  = 0;
            $totalEarlyMinutes = 0;
            $lateMinutes       = 0;
            $chargeableMinutes = 0;
            $isLateWarning     = false;
            $lateWarningNote   = '';
        }


        [$lateHours, $lateDeduction] = $this->calcLateDeduction($chargeableMinutes, $totalPerHour);



        // ── KPI ──────────────────────────────────────────────────────

        $kpiData      = $hasActivePeriod
            ? $this->getKpiData($userId, $employmentFrom, $employmentTo)
            : [];

        $kpiDeduction = 0;

        $kpiBonus     = 0;

        $kpiOverDays  = 0;

        $kpiUnderDays = 0;



        foreach ($kpiData as $kDay) {

            $spd    = (float)$kDay['salary_per_day'];

            $actual = (float)$kDay['salary_actual'];



            if ((int)$kDay['is_deducted'] === 1) {

                $kpiDeduction += max(0, $spd - $actual);

                $kpiUnderDays++;

            } elseif ($actual > $spd) {

                $kpiBonus += ($actual - $spd);

                $kpiOverDays++;

            }

        }

        $kpiDeduction = (int)round($kpiDeduction);

        $kpiBonus     = (int)round($kpiBonus);

        if ($isLumpSum) {
            // Lương khoán không bị trừ KPI, vẫn giữ thưởng KPI và đủ chuyên cần.
            $kpiDeduction = 0;
        }


        // ── Tỷ lệ ngày ───────────────────────────────────────────────

        $basicReceived = $workingDays > 0

            ? round($basicSalary * ($totalPaidDays / $workingDays)) : 0;


        // ── Phụ trội làm đêm (30% theo giờ thực tế làm trong khung ca đêm) ─────
        $isNightShift     = $hasActivePeriod && $this->isNightShiftWorker($userId, $employmentFrom, $employmentTo);
        $nightHoursActual = $hasActivePeriod
            ? $this->getNightHoursWorked($userId, $employmentFrom, $employmentTo)
            : 0;
        $nightShiftBonus  = $nightHoursActual > 0
            ? (int)round($salaryPerHour * $nightHoursActual * self::NIGHT_SHIFT_MULTIPLIER)
            : 0;


        $allowanceRatio = $workingDays > 0

            ? min(1.0, $totalPaidDays / $workingDays) : 0;



        // Ăn ca: chỉ ngày thực đi làm

        $mealRatio = $workingDays > 0

            ? min(1.0, $actualWorkdays / $workingDays) : 0;



        // ── Ăn ca OT: bù tiền khi đủ giờ chưa ăn, trừ tiền khi thiếu giờ đã ăn ──

        $otMealSummary = $hasActivePeriod
            ? $this->getOTMealSummary($userId, $employmentFrom, $employmentTo)
            : ['bonus_days' => 0, 'deduct_days' => 0];
        $otMealDays = $otMealSummary['bonus_days'];
        $otMealDeductDays = $otMealSummary['deduct_days'];

        $otMealBonus   = $otMealDays * self::OT_MEAL_ALLOWANCE;
        $otMealDeduction = $otMealDeductDays * self::OT_MEAL_ALLOWANCE;



        // ── Trợ cấp thực nhận ────────────────────────────────────────

        $mealReceived = $isLumpSum ? round($mealAllow * $allowanceRatio) : 0; // Lương khoán nhận đủ phụ cấp hợp đồng; lương công không trả tiền ăn ca.

        $clothesReceived   = round($clothesAllow   * $allowanceRatio);

        $phoneReceived     = round($phoneAllow     * $allowanceRatio);

        $transportReceived = round($transportAllow * $allowanceRatio);

        $housingReceived   = round($housingAllow   * $allowanceRatio); // ✅ Trợ cấp nhà ở

        $performReceived   = round($performBonus   * $allowanceRatio);

        $responsibilityReceived = round($responsibilityAllow * $allowanceRatio);
        $seniorityReceived      = round($seniorityAllow      * $allowanceRatio);


        $otherComponentsReceived = 0;

        foreach ($salary['all_components'] as $comp) {

            $code = $comp['component_code'];

            if (in_array($code, [

                'basic', 'meal', 'clothes', 'phone',

                'transport', 'housing',                 // ✅ loại housing ra khỏi "other"

                'responsibility', 'seniority', // ✅ loại ra để không tính trùng vào OT base
                'performance', 'attendance_bonus'
            ])) continue;
            if (!in_array($comp['component_type'], ['earning', 'bonus'])) continue;

            $otherComponentsReceived += round((int)$comp['amount'] * $allowanceRatio);

        }



        // ── Chuyên cần ───────────────────────────────────────────────

        $kpiHasDeduction = $kpiDeduction > 0;

        $attendEligible  = ($allowanceRatio >= 1.0 && !$kpiHasDeduction);

        $attendReceived  = ($attendEligible && $attendBonus > 0) ? $attendBonus : 0;



        // ── OT ───────────────────────────────────────────────────────

        $otWeekdayAmt      = round($otWeekdayHours      * $salaryPerHour * self::OT_WEEKDAY);
        $otWeekendAmt      = round($otWeekendHours      * $salaryPerHour * self::OT_WEEKEND);
        $otHolidayAmt      = round($otHolidayHours      * $salaryPerHour * self::OT_HOLIDAY);
        $otNightWeekdayAmt = round($otNightWeekdayHours * $salaryPerHour * self::OT_NIGHT_WEEKDAY);
        $otNightWeekendAmt = round($otNightWeekendHours * $salaryPerHour * self::OT_NIGHT_WEEKEND);
        $otNightHolidayAmt = round($otNightHolidayHours * $salaryPerHour * self::OT_NIGHT_HOLIDAY);
        // Backward compat: tổng 3 loại đêm
        $otNightAmt        = $otNightWeekdayAmt + $otNightWeekendAmt + $otNightHolidayAmt;
        $totalOtAmt        = $otWeekdayAmt + $otWeekendAmt + $otHolidayAmt + $otNightAmt;


        // ── Phép tồn ─────────────────────────────────────────────────

        $periodYear     = (int)($period['period_year'] ?? (int)substr($period['period_from'], 0, 4));

        $leaveTotal     = $this->calcAnnualLeave($userId, $periodYear);

        $leaveUsed      = $this->getLeaveUsed($userId, $periodYear);

        $leaveRemaining = max(0, $leaveTotal - $leaveUsed);

        $leavePayout    = 0;



        // ── BHXH ─────────────────────────────────────────────────────

        $hasInsurance = (int)($profile['has_social_insurance'] ?? 0);
        $siBase       = $otBase;

        $siEmployee   = $hasInsurance ? round($siBase * self::SI_EMPLOYEE_RATE) : 0;

        $siCompany    = $hasInsurance ? round($siBase * self::SI_COMPANY_RATE)  : 0;



        // ── Thuế TNCN ────────────────────────────────────────────────

        $dependants         = (int)($profile['dependants'] ?? 0);

        $dependantDeduction = $dependants * self::DEPENDANT_DEDUCTION;



        $grossForTax = $basicReceived

                     + $responsibilityReceived
                     + $seniorityReceived
                     + $nightShiftBonus  // phụ trội làm đêm
                     + $mealReceived
                     + $clothesReceived
                     + $phoneReceived
                     + $transportReceived
                     + $housingReceived          // ✅ cộng nhà ở vào gross tính thuế
                     + $performReceived
                     + $otherComponentsReceived
                     + $attendReceived
                     + $totalOtAmt
                     + $otMealBonus
                     + $kpiBonus;


        $taxableIncome = max(0,

            $grossForTax - $siEmployee

            - self::PERSONAL_DEDUCTION

            - $dependantDeduction

        );

        $resignationPitAmount = $hasResignation
            ? (int)round($grossForTax * self::RESIGNATION_PIT_RATE)
            : 0;
        $flatPit = (int)($profile['flat_pit_10'] ?? 0) === 1;
        $flatPitAmount = $flatPit
            ? (int)round(($grossForTax + $leavePayout) * self::RESIGNATION_PIT_RATE)
            : 0;
        $pitAmount = $flatPit
            ? $flatPitAmount
            : ($hasResignation ? $resignationPitAmount : $this->calcPIT($taxableIncome, $periodYear));



        $grossSalary = $grossForTax + $leavePayout;

        $netSalary   = max(0,

            $grossSalary

            - $siEmployee

            - $pitAmount

            - $lateDeduction

            - $kpiDeduction

            - $otMealDeduction

        );



        // ── Ghi chú tự động ──────────────────────────────────────────

        $remarkParts = [];

        if ($isLumpSum)
            $remarkParts[] = "Lương khoán: nhận đủ lương, không phụ thuộc chấm công";

        if ($nightShiftBonus > 0)
            $remarkParts[] = "Phụ trội đêm: +".number_format($nightShiftBonus)." đ (30% × ".number_format($nightHoursActual,1)."h × lương CB/giờ)";
        if ($otMealBonus > 0)
            $remarkParts[] = "Ăn ca OT: +".number_format($otMealBonus)." đ ($otMealDays ngày OT ≥3h chưa ăn, không tính CN/lễ)";
        if ($otMealDeduction > 0)
            $remarkParts[] = "Trừ ăn ca OT: -".number_format($otMealDeduction)." đ ($otMealDeductDays ngày OT <3h đã ăn, không tính CN/lễ)";
        if ($responsibilityReceived > 0)
            $remarkParts[] = "PC Trách nhiệm: +".number_format($responsibilityReceived)." đ";
        if ($seniorityReceived > 0)
            $remarkParts[] = "PC Thâm niên: +".number_format($seniorityReceived)." đ";
        if ($kpiBonus > 0)
            $remarkParts[] = "Thưởng KPI: +".number_format($kpiBonus)." đ ($kpiOverDays ngày vượt)";
        if ($kpiDeduction > 0)

            $remarkParts[] = "Trừ KPI: -".number_format($kpiDeduction)." đ ($kpiUnderDays ngày không đạt)";

        if ($lateDeduction > 0) {

            $note = "Trừ muộn/sớm: -".number_format($lateDeduction)." đ";

            if ($totalLateMinutes  > 0) $note .= " (trễ: {$totalLateMinutes}p";

            if ($totalEarlyMinutes > 0) $note .= ($totalLateMinutes > 0 ? ", " : " (")."về sớm: {$totalEarlyMinutes}p";

            if ($totalLateMinutes  > 0 || $totalEarlyMinutes > 0) $note .= ")";

            $remarkParts[] = $note;

        }

        if ($holidayPaidDays > 0)

            $remarkParts[] = "Nghỉ lễ: {$holidayPaidDays} ngày (hưởng lương)";
        if ($hasResignation)
            $remarkParts[] = "Nghỉ việc: không hưởng ngày lễ nguyên lương";
        if ($flatPit)
            $remarkParts[] = "Trừ thuế TNCN 10%: -".number_format($flatPitAmount)." đ (10% × tổng thu nhập)";
        elseif ($hasResignation)
            $remarkParts[] = "Nghỉ việc: thuế TNCN = 10% × lương gross (-".number_format($resignationPitAmount)." đ)";

        if (!$attendEligible && $attendBonus > 0)

            $remarkParts[] = $kpiHasDeduction

                ? "Không có chuyên cần: bị trừ KPI"

                : "Không có chuyên cần: nghỉ không lương {$unpaidLeaveDays} ngày";

        if ($hasInsurance)

            $remarkParts[] = "BHXH NV: -".number_format($siEmployee)." đ (10.5% × (Lương CB + PC trách nhiệm + PC thâm niên))";



        return [

            'period_id'                  => $periodId,

            'user_id'                    => $userId,

            'is_lump_sum'                => $isLumpSum ? 1 : 0,

            'basic_salary'               => $basicSalary,

            'working_days_standard'      => $workingDays,

            'salary_per_day'             => $salaryPerDay,

            'salary_per_hour'            => $totalPerHour,

            'basic_salary_per_hour'      => $salaryPerHour,

            'actual_workdays'            => $actualWorkdays,

            'paid_leave_days'            => $paidLeaveDays,

            'other_paid_leave_days'      => $otherPaidLeaveDays,

            'unpaid_leave_days'          => $unpaidLeaveDays,

            'late_early_hours'           => $lateHours,

            'late_early_deduction'       => $lateDeduction,

            'total_paid_days'            => $totalPaidDays,

            'basic_salary_received'      => $basicReceived,

            'meal_allowance'             => $mealAllow,

            'meal_received'              => $mealReceived,

            'ot_meal_days'               => $otMealDays,

            'ot_meal_bonus'              => $otMealBonus,

            'ot_meal_deduct_days'        => $otMealDeductDays,

            'ot_meal_deduction'          => $otMealDeduction,

            'clothes_allowance'          => $clothesAllow,

            'clothes_received'           => $clothesReceived,

            'phone_allowance'            => $phoneAllow,

            'phone_received'             => $phoneReceived,

            'transport_allowance'        => $transportAllow,

            'transport_received'         => $transportReceived,

            'housing_allowance'          => $housingAllow,   // ✅

            'housing_received'           => $housingReceived, // ✅

            'responsibility_allowance'          => $responsibilityAllow,
            'responsibility_allowance_received' => $responsibilityReceived,
            'seniority_allowance'               => $seniorityAllow,
            'seniority_allowance_received'      => $seniorityReceived,
            'performance_bonus'          => $performReceived,
            'attendance_bonus'           => $attendReceived,
            'attendance_bonus_eligible'  => $attendEligible ? 1 : 0,

            'ot_weekday_hours'           => $otWeekdayHours,

            'ot_weekend_hours'           => $otWeekendHours,

            'ot_holiday_hours'           => $otHolidayHours,

            'ot_night_hours'             => $otNightWeekdayHours + $otNightWeekendHours + $otNightHolidayHours, // backward compat
            'ot_night_weekday_hours'     => $otNightWeekdayHours,
            'ot_night_weekend_hours'     => $otNightWeekendHours,
            'ot_night_holiday_hours'     => $otNightHolidayHours,
            'ot_weekday_amount'          => $otWeekdayAmt,
            'ot_weekend_amount'          => $otWeekendAmt,
            'ot_holiday_amount'          => $otHolidayAmt,
            'ot_night_amount'            => $otNightAmt, // backward compat
            'ot_night_weekday_amount'    => $otNightWeekdayAmt,
            'ot_night_weekend_amount'    => $otNightWeekendAmt,
            'ot_night_holiday_amount'    => $otNightHolidayAmt,
            'total_ot_amount'            => $totalOtAmt,
            'kpi_bonus'                  => $kpiBonus,

            'kpi_over_days'              => $kpiOverDays,

            'kpi_under_days'             => $kpiUnderDays,

            'annual_leave_total'         => $leaveTotal,

            'annual_leave_used'          => $leaveUsed,

            'annual_leave_remaining'     => $leaveRemaining,

            'annual_leave_payout'        => $leavePayout,

            'other_income'               => $otherComponentsReceived,

            'adjustment'                 => 0,

            'other_bonus'                => 0,

            'night_shift_bonus'          => $nightShiftBonus,
            'is_night_shift'             => $isNightShift ? 1 : 0,
            'has_social_insurance'       => $hasInsurance,

            'si_employee'                => $siEmployee,

            'si_company'                 => $siCompany,

            'dependants'                 => $dependants,

            'personal_deduction'         => self::PERSONAL_DEDUCTION,

            'dependant_deduction'        => $dependantDeduction,

            'ot_exclude_pit'             => 0,

            'taxable_income'             => $taxableIncome,

            'pit_amount'                 => $pitAmount,

            'late_deduction'             => $lateDeduction,

            'kpi_deduction'              => $kpiDeduction,

            'gross_salary'               => $grossSalary,

            'advance_payment'            => 0,

            'net_salary'                 => $netSalary,

            'pit_adjustment'             => 0,

            'bank_transfer'              => $netSalary,

            'remark'                     => implode('; ', $remarkParts),

            'is_late_warning'            => $isLateWarning ? 1 : 0,

            'late_warning_note'          => $lateWarningNote,

            'manually_adjusted'          => 0,

        ];

    }



    public function getSalaryPerDay(int $userId, ?string $refDate = null): array

    {

        if ($refDate) {

            $stmt = $this->pdo->prepare("

                SELECT working_days FROM payroll_periods

                WHERE status != 'locked'

                  AND period_from <= ? AND period_to >= ?

                ORDER BY period_from DESC LIMIT 1

            ");

            $stmt->execute([$refDate, $refDate]);

        } else {

            $stmt = $this->pdo->prepare("

                SELECT working_days FROM payroll_periods

                WHERE status != 'locked'

                ORDER BY period_from DESC LIMIT 1

            ");

            $stmt->execute();

        }

        $period      = $stmt->fetch(PDO::FETCH_ASSOC);

        $workingDays = $period ? (int)$period['working_days'] : 26;



        $salary = $this->getSalaryComponents($userId);



        $totalNoAttend = 0;

        foreach ($salary['all_components'] as $comp) {

            if ($comp['component_code'] === 'attendance_bonus') continue;

            if (in_array($comp['component_type'], ['earning', 'bonus']))

                $totalNoAttend += (int)$comp['amount'];

        }



        $salaryPerDay = $workingDays > 0 ? round($totalNoAttend / $workingDays) : 0;



        return [

            'salary_per_day' => $salaryPerDay,

            'working_days'   => $workingDays,

            'total_salary'   => $totalNoAttend,

        ];

    }

    private function calcHolidayPaidDays(string $from, string $to): int

    {

        $stmt = $this->pdo->prepare(

            "SELECT holiday_date FROM holidays WHERE holiday_date BETWEEN ? AND ?"

        );

        $stmt->execute([$from, $to]);

        return count(array_filter(

            $stmt->fetchAll(PDO::FETCH_COLUMN),

            fn($date) => (int)(new DateTime($date))->format('N') <= 5

        ));

    }



    private function getOTMealSummary(int $userId, string $from, string $to): array

    {

        try {

            $hStmt = $this->pdo->prepare(

                "SELECT holiday_date FROM holidays WHERE holiday_date BETWEEN ? AND ?"

            );

            $hStmt->execute([$from, $to]);

            $holidays    = $hStmt->fetchAll(PDO::FETCH_COLUMN);

            $holidayList = empty($holidays)

                ? "'0000-00-00'"

                : implode(',', array_map(fn($d) => $this->pdo->quote($d), $holidays));



            $stmt = $this->pdo->prepare("

                SELECT
                    COALESCE(SUM(CASE WHEN total_hours >= ? AND meal_registered = 0 THEN 1 ELSE 0 END), 0) AS bonus_days,
                    COALESCE(SUM(CASE WHEN total_hours < ? AND meal_registered = 1 THEN 1 ELSE 0 END), 0) AS deduct_days

                FROM (

                    SELECT ot_date, SUM(hours) AS total_hours,
                        MAX(CASE WHEN ot_meal_registered = 1 THEN 1 ELSE 0 END) AS meal_registered

                    FROM overtime_requests

                    WHERE user_id = ?

                      AND status  = 'approved'

                      AND ot_date BETWEEN ? AND ?

                      AND DAYOFWEEK(ot_date) != 1

                      AND ot_date NOT IN ($holidayList)

                    GROUP BY ot_date

                ) AS daily_ot

            ");

            $stmt->execute([self::OT_MEAL_MIN_HOURS, self::OT_MEAL_MIN_HOURS, $userId, $from, $to]);

            $summary = $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'bonus_days' => (int)($summary['bonus_days'] ?? 0),
                'deduct_days' => (int)($summary['deduct_days'] ?? 0),
            ];

        } catch (\Throwable $e) {

            error_log("getOTMealSummary error uid=$userId: " . $e->getMessage());

            return ['bonus_days' => 0, 'deduct_days' => 0];

        }

    }



    private function getKpiData(int $userId, string $from, string $to): array

    {

        try {

            $stmt = $this->pdo->prepare("

                SELECT kr.salary_actual, kr.salary_per_day,

                       kr.is_deducted,  ka.assign_date

                FROM kpi_results kr

                JOIN kpi_assignments ka ON kr.kpi_assignment_id = ka.id

                WHERE ka.user_id = ? AND ka.assign_date BETWEEN ? AND ?

            ");

            $stmt->execute([$userId, $from, $to]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        } catch (\Throwable $e) {

            error_log("getKpiData error uid=$userId: " . $e->getMessage());

            return [];

        }

    }



    private function calcAnnualLeave(int $userId, int $periodYear): int

    {

        $stmt = $this->pdo->prepare("

            SELECT date_joined, annual_leave_total

            FROM employee_profiles WHERE user_id = ?

        ");

        $stmt->execute([$userId]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);



        $leavePerYear = (int)($row['annual_leave_total'] ?? 12);

        $dateJoined   = $row['date_joined'] ?? null;

        if (!$dateJoined || $periodYear <= 0) return $leavePerYear;



        $joined   = new DateTime($dateJoined);

        $joinYear = (int)$joined->format('Y');

        if ($joinYear < $periodYear) return $leavePerYear;

        if ($joinYear > $periodYear) return 0;



        $joinMonth    = (int)$joined->format('m');

        $joinDay      = (int)$joined->format('d');

        $startMonth   = ($joinDay > 1) ? $joinMonth + 1 : $joinMonth;

        $monthsWorked = max(0, 12 - $startMonth + 1);

        return (int)round($monthsWorked * $leavePerYear / 12);

    }



    // Chỉ tính ngày công khi đã có giờ ra. Ngày quên chấm công ra = 0 công
    // cho tới khi được bổ sung giờ ra (api/attendance/update.php).
    private function getAttendanceData(int $userId, string $from, string $to, bool $excludeHolidays = true): array

    {

        try {

            $hStmt = $this->pdo->prepare(

                "SELECT holiday_date FROM holidays WHERE holiday_date BETWEEN ? AND ?"

            );

            $hStmt->execute([$from, $to]);

            $holidays    = $hStmt->fetchAll(PDO::FETCH_COLUMN);

            $holidayList = empty($holidays)

                ? "'0000-00-00'"

                : implode(',', array_map(fn($d) => $this->pdo->quote($d), $holidays));

            // Miễn LATE_GRACE_MINUTES phút cho MỖI NGÀY (trễ + về sớm), không cộng dồn cả tháng.
            $graceMinutes = (int)self::LATE_GRACE_MINUTES;

            $nonHolidayCondition = $excludeHolidays ? " AND work_date NOT IN ($holidayList)" : '';



            $stmt = $this->pdo->prepare("

                SELECT

                    COUNT(

                        CASE WHEN check_in IS NOT NULL

                             AND DAYOFWEEK(work_date) != 1

                             AND check_out IS NOT NULL

                             $nonHolidayCondition

                        THEN 1 END

                    ) AS actual_workdays,

                    COALESCE(SUM(

                        CASE WHEN is_late = 1

                             AND DAYOFWEEK(work_date) != 1

                             AND check_out IS NOT NULL

                             $nonHolidayCondition

                        THEN late_minutes ELSE 0 END

                    ), 0) AS total_late_minutes,

                    COALESCE(SUM(

                        CASE WHEN early_leave = 1

                             AND DAYOFWEEK(work_date) != 1

                             AND check_out IS NOT NULL

                             $nonHolidayCondition

                        THEN early_leave_minutes ELSE 0 END

                    ), 0) AS total_early_minutes,

                    COALESCE(SUM(
                        CASE WHEN (is_late = 1 OR early_leave = 1)
                             AND DAYOFWEEK(work_date) != 1
                             AND check_out IS NOT NULL
                             $nonHolidayCondition
                        THEN GREATEST(0,
                            (CASE WHEN is_late = 1 THEN late_minutes ELSE 0 END)
                            + (CASE WHEN early_leave = 1 THEN early_leave_minutes ELSE 0 END)
                            - $graceMinutes)
                        ELSE 0 END
                    ), 0) AS chargeable_late_early_minutes,

                    GROUP_CONCAT(

                        CASE WHEN (is_late = 1 OR early_leave = 1)

                             AND DAYOFWEEK(work_date) != 1

                             AND check_out IS NOT NULL

                             $nonHolidayCondition

                        THEN CONCAT(

                            DATE_FORMAT(work_date, '%%d/%%m'),

                            CASE WHEN is_late = 1 AND early_leave = 1 THEN '(T+S)'

                                 WHEN is_late = 1   THEN '(T)'

                                 ELSE '(S)' END

                        ) END

                        ORDER BY work_date SEPARATOR ', '

                    ) AS late_early_dates

                FROM attendance_logs

                WHERE user_id = ? AND work_date BETWEEN ? AND ?

            ");

            $stmt->execute([$userId, $from, $to]);

            return $stmt->fetch(PDO::FETCH_ASSOC) ?: $this->emptyAttendance();

        } catch (\Throwable $e) {

            error_log("getAttendanceData error uid=$userId: " . $e->getMessage());

            return $this->emptyAttendance();

        }

    }



    // ─────────────────────────────────────────────────────────────────────

    // PRIVATE: Số ngày lễ rơi vào Thứ 2–Thứ 7 (được hưởng lương)

    // Chỉ tính ngày lễ >= ngày vào làm của nhân viên (date_joined)

    // ─────────────────────────────────────────────────────────────────────

    private function getHolidayWorkDays(string $from, string $to, int $userId = 0): float

    {

        // Lấy ngày vào làm của nhân viên

        $joinedDate = null;

        if ($userId > 0) {

            $stmt = $this->pdo->prepare(

                "SELECT date_joined FROM employee_profiles WHERE user_id = ?"

            );

            $stmt->execute([$userId]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $joinedDate = $row['date_joined'] ?? null;

        }



        $stmt = $this->pdo->prepare(

            "SELECT holiday_date FROM holidays WHERE holiday_date BETWEEN ? AND ?"

        );

        $stmt->execute([$from, $to]);

        $holidays = $stmt->fetchAll(PDO::FETCH_COLUMN);



        $count = 0;

        foreach ($holidays as $hDate) {

            // Bỏ qua Chủ Nhật

            if ((int)(new DateTime($hDate))->format('N') === 7) continue;

            // Bỏ qua ngày lễ trước ngày vào làm

            if ($joinedDate && $hDate < $joinedDate) continue;

            $count++;

        }

        return (float)$count;

    }



    private function getLeaveData(int $userId, string $from, string $to): array

    {

        try {

            $stmt = $this->pdo->prepare("

                SELECT

                    COALESCE(SUM(

                        CASE WHEN leave_type = 'annual' THEN

                            DATEDIFF(LEAST(end_date, :to1), GREATEST(start_date, :from1)) + 1

                        ELSE 0 END

                    ), 0) AS paid_leave_days,

                    0 AS other_paid_leave_days,

                    COALESCE(SUM(

                        CASE WHEN leave_type IN ('sick', 'unpaid', 'other') THEN

                            DATEDIFF(LEAST(end_date, :to2), GREATEST(start_date, :from2)) + 1

                        ELSE 0 END

                    ), 0) AS unpaid_leave_days

                FROM leave_requests

                WHERE user_id  = :uid

                  AND status   = 'approved'

                  AND start_date <= :to4

                  AND end_date   >= :from4

            ");

            $stmt->execute([

                ':uid'   => $userId,

                ':from1' => $from, ':to1' => $to,

                ':from2' => $from, ':to2' => $to,

                ':from4' => $from, ':to4' => $to,

            ]);

            return $stmt->fetch(PDO::FETCH_ASSOC) ?: $this->emptyLeave();

        } catch (\Throwable $e) {

            error_log("getLeaveData error uid=$userId: " . $e->getMessage());

            return $this->emptyLeave();

        }

    }



    private function getOTData(int $userId, string $from, string $to): array

    {

        try {

            $stmt = $this->pdo->prepare("

                SELECT

                    COALESCE(SUM(CASE WHEN ot_type = 'weekday'       THEN hours ELSE 0 END), 0) AS ot_weekday_hours,
                    COALESCE(SUM(CASE WHEN ot_type = 'weekend'       THEN hours ELSE 0 END), 0) AS ot_weekend_hours,
                    COALESCE(SUM(CASE WHEN ot_type = 'holiday'       THEN hours ELSE 0 END), 0) AS ot_holiday_hours,
                    COALESCE(SUM(CASE WHEN ot_type = 'night_weekday' THEN hours ELSE 0 END), 0) AS ot_night_weekday_hours,
                    COALESCE(SUM(CASE WHEN ot_type = 'night_weekend' THEN hours ELSE 0 END), 0) AS ot_night_weekend_hours,
                    COALESCE(SUM(CASE WHEN ot_type = 'night_holiday' THEN hours ELSE 0 END), 0) AS ot_night_holiday_hours
                FROM overtime_requests
                WHERE user_id = ? AND status = 'approved'
                  AND ot_date BETWEEN ? AND ?
            ");
            $stmt->execute([$userId, $from, $to]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: $this->emptyOT();
        } catch (\Throwable $e) {
            error_log("getOTData error uid=$userId: " . $e->getMessage());
            return $this->emptyOT();
        }
    }


    private function getLeaveUsed(int $userId, int $year): float

    {

        try {

            $stmt = $this->pdo->prepare("

                SELECT COALESCE(SUM(total_days), 0)

                FROM leave_requests

                WHERE user_id = ? AND status = 'approved'

                  AND leave_type = 'annual' AND YEAR(start_date) = ?

            ");

            $stmt->execute([$userId, $year]);

            return (float)$stmt->fetchColumn();

        } catch (\Throwable $e) {

            error_log("getLeaveUsed error uid=$userId: " . $e->getMessage());

            return 0;

        }

    }



    // $chargeableMinutes: số phút trễ/về sớm đã trừ phần được miễn mỗi ngày.
    private function calcLateDeduction(float $chargeableMinutes, int $salaryPerHour): array
    {
        if ($chargeableMinutes <= 0) return [0.0, 0];

        $blocks    = (int)ceil($chargeableMinutes / self::LATE_BLOCK_MINUTES);
        $lateHours = round($blocks * (self::LATE_BLOCK_MINUTES / 60), 2);
        $deduction = (int)round($blocks * ($salaryPerHour / 2));

        return [$lateHours, $deduction];
    }

    private function calcPIT(int $taxableIncome, int $periodYear = 2026): int

    {

        if ($taxableIncome <= 0) return 0;

        $tax = 0; $prev = 0;

        $brackets = $periodYear >= 2026 ? self::PIT_BRACKETS_2026 : self::PIT_BRACKETS;

        foreach ($brackets as [$limit, $rate]) {

            if ($taxableIncome <= $prev) break;

            $tax += (min($taxableIncome, $limit) - $prev) * $rate;

            $prev = $limit;

            if ($taxableIncome <= $limit) break;

        }

        return (int)round($tax);

    }



    private function emptyAttendance(): array

    {

        return [

            'actual_workdays'     => 0,

            'total_late_minutes'  => 0,

            'total_early_minutes' => 0,

            'chargeable_late_early_minutes' => 0,

            'late_early_dates'    => '',

        ];

    }



    private function emptyLeave(): array

    {

        return [

            'paid_leave_days'       => 0,

            'other_paid_leave_days' => 0,

            'unpaid_leave_days'     => 0,

        ];

    }



    private function emptyOT(): array

    {

        return [

            'ot_weekday_hours'       => 0,
            'ot_weekend_hours'       => 0,
            'ot_holiday_hours'       => 0,
            'ot_night_weekday_hours' => 0,
            'ot_night_weekend_hours' => 0,
            'ot_night_holiday_hours' => 0,
        ];
    }


    private function getPeriod(int $id): array

    {

        $stmt = $this->pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");

        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    }



    private function getProfile(int $userId): array

    {

        $stmt = $this->pdo->prepare("SELECT * FROM employee_profiles WHERE user_id = ?");

        $stmt->execute([$userId]);

        $profile = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$profile) return [];

        if (!isset($profile['annual_leave_total']))   $profile['annual_leave_total']   = 12;

        if (!isset($profile['dependants']))            $profile['dependants']           = 0;

        if (!isset($profile['has_social_insurance']))  $profile['has_social_insurance'] = 0;

        return $profile;

    }



    private function getSalaryComponents(int $userId): array

    {

        $stmt = $this->pdo->prepare("

            SELECT es.id, es.component_id, es.custom_name, es.custom_name_en,

                   es.amount, es.component_type, es.approval_status,

                   sc.component_code, sc.component_name,

                   sc.component_name_en AS sc_name_en,

                   sc.component_type AS sc_type

            FROM employee_salaries es

            LEFT JOIN salary_components sc ON es.component_id = sc.id

            WHERE es.user_id = ? AND es.is_active = 1

            ORDER BY

                CASE WHEN es.approval_status = 'approved' THEN 0 ELSE 1 END ASC,

                es.id ASC

        ");

        $stmt->execute([$userId]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);


        // Group by component_id: only include approved entries
        $grouped = [];  // component_id => row
        $custom  = [];  // rows without component_id (custom entries)

        foreach ($rows as $r) {

            // Skip unapproved entries
            if (($r['approval_status'] ?? 'pending') !== 'approved') continue;

            if ($r['component_id']) {

                $cid = (int)$r['component_id'];

                if (!isset($grouped[$cid])) {

                    $grouped[$cid] = $r;

                }

            } else {

                $custom[] = $r;

            }

        }

        $finalRows = array_values($grouped);

        // For custom rows (no component_id): prefer approved per name, else keep all
        $customGrouped = [];

        foreach ($custom as $r) {

            $key = strtolower(trim($r['custom_name'] ?? ''));

            if ($key === '') {

                $finalRows[] = $r;

            } elseif (!isset($customGrouped[$key])) {

                $customGrouped[$key] = $r;

            }

        }

        foreach ($customGrouped as $r) {

            $finalRows[] = $r;

        }


        $map = [];

        foreach ($finalRows as $r) {

            $code = $r['component_code'] ?? null;

            if ($code) {

                $map[$code] = (int)$r['amount'];

            }

        }

        $map['all_components'] = $finalRows;

        return $map;

    }


    private function isNightShiftWorker(int $userId, string $from, string $to): bool
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM employee_shifts es
                JOIN work_shifts ws ON es.shift_id = ws.id
                WHERE es.user_id = ?
                  AND ws.is_night_shift = 1
                  AND es.effective_date <= ?
                  AND (es.end_date IS NULL OR es.end_date >= ?)
            ");
            $stmt->execute([$userId, $to, $from]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function getNightHoursWorked(int $userId, string $from, string $to): float
    {
        try {
            // Lấy TẤT CẢ khoảng thời gian ca đêm của NV trong kỳ
            $stmt = $this->pdo->prepare("
                SELECT es.effective_date, COALESCE(es.end_date, :to1) AS end_date
                FROM employee_shifts es
                JOIN work_shifts ws ON es.shift_id = ws.id
                WHERE es.user_id = :uid
                  AND ws.is_night_shift = 1
                  AND es.effective_date <= :to2
                  AND (es.end_date IS NULL OR es.end_date >= :from1)
                ORDER BY es.effective_date ASC
            ");
            $stmt->execute([':uid' => $userId, ':to1' => $to, ':to2' => $to, ':from1' => $from]);
            $nightRanges = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($nightRanges)) return 0.0;

            $totalDays = 0;
            foreach ($nightRanges as $range) {
                // Clamp range to period
                $rangeFrom = max($range['effective_date'], $from);
                $rangeTo   = min($range['end_date'], $to);

                if ($rangeFrom > $rangeTo) continue;

                // Đếm ngày thực tế đi làm trong khoảng ca đêm này (loại CN + lễ)
                $stmt2 = $this->pdo->prepare("
                    SELECT COUNT(*) FROM attendance_logs al
                    LEFT JOIN holidays h ON h.holiday_date = al.work_date
                    WHERE al.user_id = ?
                      AND al.check_in IS NOT NULL
                      AND al.work_date BETWEEN ? AND ?
                      AND DAYOFWEEK(al.work_date) != 1
                      AND h.holiday_date IS NULL
                ");
                $stmt2->execute([$userId, $rangeFrom, $rangeTo]);
                $totalDays += (int)$stmt2->fetchColumn();
            }

            return (float)($totalDays * self::WORK_HOURS_PER_DAY);
        } catch (\Throwable $e) {
            error_log("getNightHoursWorked error uid=$userId: " . $e->getMessage());
            return 0.0;
        }
    }
}
