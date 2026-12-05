<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
$pdo  = getDBConnection();

if (mMethod() === 'POST') {
    $otDate    = mStr('ot_date');
    $otType    = mStr('ot_type');
    $startTime = mStr('start_time');
    $hours     = (float)(mBody()['hours'] ?? 0);
    $reason    = mStr('reason');
    $meal      = mBody()['ot_meal_registered'] ?? null;

    if (!mValidDate($otDate))                 mFail('Vui lòng chọn ngày OT hợp lệ.');
    if ($otDate < date('Y-m-d'))              mFail('Không thể đăng ký OT cho ngày đã qua.');
    if (!in_array($otType, ['weekday', 'weekend', 'holiday', 'night_weekday', 'night_weekend', 'night_holiday'], true)) mFail('Loại OT không hợp lệ.');
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startTime)) mFail('Vui lòng nhập giờ bắt đầu dạng HH:MM.');
    if ($hours <= 0)                          mFail('Số giờ OT phải lớn hơn 0.');
    if ($hours > 12)                          mFail('OT không được vượt quá 12 giờ/ngày.');
    if ($reason === '')                       mFail('Vui lòng nhập lý do OT.');
    if (!is_bool($meal) && !in_array($meal, [0, 1, '0', '1'], true)) mFail('Vui lòng chọn có đăng ký ăn tăng ca hay không.');

    $start   = DateTime::createFromFormat('Y-m-d H:i', $otDate . ' ' . $startTime);
    $end     = (clone $start)->modify('+' . (int)round($hours * 60) . ' minutes');
    $startDb = $start->format('H:i:s');
    $endDb   = $end->format('H:i:s');

    $st = $pdo->prepare("SELECT COUNT(*) FROM overtime_requests WHERE user_id = ? AND ot_date = ? AND status != 'rejected'");
    $st->execute([$user['id'], $otDate]);
    if ((int)$st->fetchColumn() > 0) {
        mFail('Bạn đã có đơn OT cho ngày này rồi.');
    }

    $st = $pdo->prepare("
        SELECT ws.id FROM employee_shifts es JOIN work_shifts ws ON es.shift_id = ws.id
        WHERE es.user_id = ? AND es.effective_date <= ? AND (es.end_date IS NULL OR es.end_date >= ?)
        ORDER BY es.effective_date DESC LIMIT 1
    ");
    $st->execute([$user['id'], $otDate, $otDate]);
    $shiftId = $st->fetchColumn() ?: null;

    $pdo->prepare("
        INSERT INTO overtime_requests (user_id, ot_date, start_time, end_time, hours, reason, ot_type, shift_id, ot_meal_registered, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
    ")->execute([$user['id'], $otDate, $startDb, $endDb, $hours, $reason, $otType, $shiftId, (int)(bool)(int)$meal]);
    $requestId = (int)$pdo->lastInsertId();

    $managers = $pdo->query("
        SELECT id FROM users
        WHERE role_id IN (SELECT id FROM roles WHERE name IN ('production', 'manager', 'director')) AND is_active = 1
    ")->fetchAll(PDO::FETCH_COLUMN);
    $notif = $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id) VALUES (?, ?, ?, 'ot_request', ?)");
    foreach ($managers as $mgr) {
        if ((int)$mgr === $user['id']) continue;
        $notif->execute([$mgr, 'Đơn đăng ký OT mới',
            $user['full_name'] . ' đăng ký OT ngày ' . formatDate($otDate) . ' (' . substr($startDb, 0, 5) . ' – ' . substr($endDb, 0, 5) . ', ' . rtrim(rtrim(number_format($hours, 2), '0'), '.') . ' giờ)',
            $requestId]);
    }
    mOk(['id' => $requestId, 'msg' => 'Đã gửi đơn đăng ký OT.']);
}

$st = $pdo->prepare("
    SELECT ot.id, ot.ot_date, ot.start_time, ot.end_time, ot.hours, ot.actual_hours, ot.reason, ot.ot_type,
           ot.status, ot.reject_reason, ot.ot_meal_registered, ot.created_at, a.full_name AS approver_name
    FROM overtime_requests ot
    LEFT JOIN users a ON a.id = ot.approved_by
    WHERE ot.user_id = ?
    ORDER BY ot.ot_date DESC, ot.id DESC
    LIMIT 50
");
$st->execute([$user['id']]);
mOk(['items' => array_map(static function (array $r): array {
    $r['id']                 = (int)$r['id'];
    $r['hours']              = (float)$r['hours'];
    $r['actual_hours']       = $r['actual_hours'] !== null ? (float)$r['actual_hours'] : null;
    $r['ot_meal_registered'] = (int)$r['ot_meal_registered'] === 1;
    $r['start_time']         = substr($r['start_time'], 0, 5);
    $r['end_time']           = substr($r['end_time'], 0, 5);
    return $r;
}, $st->fetchAll(PDO::FETCH_ASSOC))]);
