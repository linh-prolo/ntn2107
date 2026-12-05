<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
$pdo  = getDBConnection();

if (mMethod() === 'POST') {
    $type   = mStr('leave_type');
    $start  = mStr('start_date');
    $end    = mStr('end_date');
    $reason = mStr('reason');

    if (!in_array($type, ['annual', 'sick', 'unpaid', 'other'], true)) mFail('Loại nghỉ phép không hợp lệ.');
    if (!mValidDate($start) || !mValidDate($end))                     mFail('Vui lòng chọn đầy đủ ngày bắt đầu và kết thúc.');
    if ($start > $end)                                                 mFail('Ngày kết thúc phải sau hoặc bằng ngày bắt đầu.');
    if ($reason === '')                                                mFail('Vui lòng nhập lý do.');

    $days = (int)((strtotime($end) - strtotime($start)) / 86400) + 1;

    // Hạn mức phép năm: tối đa 1 ngày mỗi tháng (giống bản web).
    if ($type === 'annual') {
        $st = $pdo->prepare("
            SELECT COALESCE(SUM(total_days), 0) FROM leave_requests
            WHERE user_id = ? AND leave_type = 'annual' AND status IN ('pending', 'approved')
              AND DATE_FORMAT(start_date, '%Y-%m') = ?
        ");
        $st->execute([$user['id'], date('Y-m', strtotime($start))]);
        if ((float)$st->fetchColumn() >= 1) {
            mFail('Bạn đã sử dụng hết 1 ngày phép năm trong tháng ' . date('m/Y', strtotime($start)) . '.');
        }
        if ($days > 1) {
            mFail('Phép năm chỉ được tối đa 1 ngày mỗi tháng.');
        }
    }

    $pdo->prepare("INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, total_days, reason) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$user['id'], $type, $start, $end, $days, $reason]);
    $requestId = (int)$pdo->lastInsertId();

    $managers = $pdo->query("
        SELECT id FROM users
        WHERE role_id IN (SELECT id FROM roles WHERE name IN ('production', 'manager', 'director')) AND is_active = 1
    ")->fetchAll(PDO::FETCH_COLUMN);
    $notif = $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id) VALUES (?, ?, ?, 'leave_request', ?)");
    foreach ($managers as $mgr) {
        if ((int)$mgr === $user['id']) continue;
        $notif->execute([$mgr, 'Đơn xin nghỉ phép mới',
            $user['full_name'] . ' xin nghỉ từ ' . formatDate($start) . ' đến ' . formatDate($end) . " ({$days} ngày)", $requestId]);
    }
    mOk(['id' => $requestId, 'msg' => 'Đã gửi đơn xin nghỉ phép.']);
}

$st = $pdo->prepare("
    SELECT lr.id, lr.leave_type, lr.start_date, lr.end_date, lr.total_days, lr.reason, lr.status,
           lr.reject_reason, lr.created_at, a.full_name AS approver_name
    FROM leave_requests lr
    LEFT JOIN users a ON a.id = lr.approved_by
    WHERE lr.user_id = ?
    ORDER BY lr.created_at DESC
    LIMIT 50
");
$st->execute([$user['id']]);
$items = array_map(static function (array $r): array {
    $r['id']         = (int)$r['id'];
    $r['total_days'] = (float)$r['total_days'];
    return $r;
}, $st->fetchAll(PDO::FETCH_ASSOC));

// Phép năm còn lại trong năm hiện tại.
$st = $pdo->prepare("SELECT annual_leave_total FROM employee_profiles WHERE user_id = ?");
$st->execute([$user['id']]);
$total = $st->fetchColumn();
$st = $pdo->prepare("SELECT COALESCE(SUM(total_days), 0) FROM leave_requests WHERE user_id = ? AND status = 'approved' AND leave_type = 'annual' AND YEAR(start_date) = ?");
$st->execute([$user['id'], (int)date('Y')]);
$used = (float)$st->fetchColumn();

mOk([
    'items'        => $items,
    'annual_total' => $total === false ? null : (int)$total,
    'annual_used'  => $used,
]);
