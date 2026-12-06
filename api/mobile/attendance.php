<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/attendance_service.php';

$user = mAuth();
$pdo  = getDBConnection();

if (mMethod() === 'POST') {
    // Ảnh từ camera điện thoại có độ phân giải lớn, cần thêm bộ nhớ để thu nhỏ.
    @ini_set('memory_limit', '512M');
    $body  = mBody();
    $lat   = isset($body['lat']) && is_numeric($body['lat']) ? (float)$body['lat'] : null;
    $lng   = isset($body['lng']) && is_numeric($body['lng']) ? (float)$body['lng'] : null;
    $photo = base64_decode((string)($body['photo'] ?? ''), true);
    if ($photo === false || $photo === '') {
        mFail('Vui lòng chụp ảnh xác nhận trước khi chấm công.');
    }
    $deviceId = mStr('device_id');
    $result = attSvcPunch($pdo, $user, mStr('action'), $lat, $lng, $photo, $deviceId !== '' ? $deviceId : null, getClientIp());
    if (!$result['ok']) {
        mFail($result['msg']);
    }
    mOk(['msg' => $result['msg'], 'warning' => $result['warning']]);
}

$month = (int)($_GET['month'] ?? date('n'));
$year  = (int)($_GET['year'] ?? date('Y'));
if ($month < 1 || $month > 12 || $year < 2020 || $year > 2100) {
    $month = (int)date('n');
    $year  = (int)date('Y');
}

$fmtLog = static function (?array $log): ?array {
    if (!$log) {
        return null;
    }
    return [
        'id'                  => (int)$log['id'],
        'work_date'           => $log['work_date'],
        'check_in'            => $log['check_in'],
        'check_out'           => $log['check_out'],
        'work_hours'          => (float)$log['work_hours'],
        'is_late'             => (int)$log['is_late'] === 1,
        'late_minutes'        => (int)$log['late_minutes'],
        'early_leave'         => (int)$log['early_leave'] === 1,
        'early_leave_minutes' => (int)$log['early_leave_minutes'],
        'missing_checkout'    => (int)($log['missing_checkout'] ?? 0) === 1,
        'location_flag'       => $log['check_in_location_flag'],
    ];
};

$today = attSvcCurrentLog($pdo, $user['id']);
$shift = attSvcShiftAtDate($pdo, $user['id'], date('Y-m-d'));

$st = $pdo->prepare("SELECT * FROM attendance_logs WHERE user_id = ? AND MONTH(work_date) = ? AND YEAR(work_date) = ? ORDER BY work_date DESC");
$st->execute([$user['id'], $month, $year]);
$logs = $st->fetchAll(PDO::FETCH_ASSOC);

$stats = ['work_days' => 0, 'work_hours' => 0.0, 'late_count' => 0, 'missing_checkout' => 0];
foreach ($logs as $log) {
    if ($log['check_in'] && $log['check_out']) {
        $stats['work_days']++;
        $stats['work_hours'] += (float)$log['work_hours'];
    } elseif ($log['check_in'] && $log['work_date'] < date('Y-m-d')) {
        $stats['missing_checkout']++;
    }
    if ((int)$log['is_late'] === 1) {
        $stats['late_count']++;
    }
}
$stats['work_hours'] = round($stats['work_hours'], 1);

$nextAction = (!$today || !$today['check_in']) ? 'check_in' : ($today['check_out'] ? 'done' : 'check_out');

mOk([
    'server_time' => date('Y-m-d H:i:s'),
    'next_action' => $nextAction,
    'today'       => $fmtLog($today),
    'shift'       => $shift ? [
        'name'       => $shift['shift_name'],
        'start_time' => substr($shift['start_time'], 0, 5),
        'end_time'   => substr($shift['end_time'], 0, 5),
    ] : null,
    'month'   => $month,
    'year'    => $year,
    'stats'   => $stats,
    'history' => array_map($fmtLog, $logs),
]);
