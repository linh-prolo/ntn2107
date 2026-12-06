<?php
/**
 * Duyệt đơn nghỉ phép và đơn OT cho cấp quản lý.
 * Quy tắc quyền giống bản web: chỉ duyệt được đơn của người có cấp thấp hơn mình, không tự duyệt.
 */
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
if (!mIsApprover($user)) {
    mFail('Bạn không có quyền duyệt đơn.', 403);
}
$pdo     = getDBConnection();
$myLevel = getRoleLevel($user['role']);

if (mMethod() === 'POST') {
    $kind     = mStr('kind');
    $id       = (int)(mBody()['id'] ?? 0);
    $decision = mStr('decision');
    $reason   = mStr('reason');

    if (!in_array($kind, ['leave', 'ot'], true) || $id <= 0 || !in_array($decision, ['approved', 'rejected'], true)) {
        mFail('Yêu cầu không hợp lệ.');
    }
    if ($decision === 'rejected' && $reason === '') {
        mFail('Vui lòng nhập lý do từ chối.');
    }

    $table = $kind === 'leave' ? 'leave_requests' : 'overtime_requests';
    $st = $pdo->prepare("
        SELECT q.*, u.id AS owner_id, r.name AS owner_role
        FROM {$table} q
        JOIN users u ON q.user_id = u.id
        JOIN roles r ON u.role_id = r.id
        WHERE q.id = ? AND q.status = 'pending'
    ");
    $st->execute([$id]);
    $req = $st->fetch(PDO::FETCH_ASSOC);
    if (!$req) {
        mFail('Đơn không tồn tại hoặc đã được xử lý.', 404);
    }
    if (!canApprove(['id' => $user['id'], 'role' => $user['role']], ['id' => (int)$req['owner_id'], 'role' => $req['owner_role']])) {
        mFail('Bạn không có quyền duyệt đơn này.', 403);
    }

    $st = $pdo->prepare("
        UPDATE {$table}
        SET status = ?, approved_by = ?, approved_at = NOW(), reject_reason = ?
        WHERE id = ? AND status = 'pending'
    ");
    $st->execute([$decision, $user['id'], $decision === 'rejected' ? $reason : null, $id]);
    if ($st->rowCount() === 0) {
        mFail('Đơn đã được người khác xử lý.', 409);
    }

    if ($kind === 'leave') {
        $msg = $decision === 'approved'
            ? 'Đơn xin nghỉ phép của bạn đã được duyệt.'
            : 'Đơn xin nghỉ phép bị từ chối: ' . $reason;
        $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id) VALUES (?, 'Kết quả đơn nghỉ phép', ?, 'leave_request', ?)")
            ->execute([$req['owner_id'], $msg, $id]);
    } else {
        $detail = 'Đơn OT ngày ' . formatDate($req['ot_date']) . ' (' . substr($req['start_time'], 0, 5) . '–' . substr($req['end_time'], 0, 5) . ', ' . (float)$req['hours'] . ' giờ)';
        if ($decision === 'approved') {
            $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id) VALUES (?, 'Đơn OT được duyệt', ?, 'ot_approved', ?)")
                ->execute([$req['owner_id'], $detail . ' đã được duyệt bởi ' . $user['full_name'], $id]);
        } else {
            $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, reference_id) VALUES (?, 'Đơn OT bị từ chối', ?, 'ot_rejected', ?)")
                ->execute([$req['owner_id'], $detail . ' bị từ chối. Lý do: ' . $reason, $id]);
        }
    }
    mOk(['msg' => $decision === 'approved' ? 'Đã duyệt đơn.' : 'Đã từ chối đơn.']);
}

$levelCase = "CASE r.name WHEN 'employee' THEN 1 WHEN 'production' THEN 2 WHEN 'warehouse' THEN 2 WHEN 'manager' THEN 3 WHEN 'accountant' THEN 4 WHEN 'director' THEN 5 ELSE 0 END";

$st = $pdo->prepare("
    SELECT lr.id, lr.leave_type, lr.start_date, lr.end_date, lr.total_days, lr.reason, lr.created_at,
           u.full_name, u.employee_code, d.name AS department_name
    FROM leave_requests lr
    JOIN users u ON lr.user_id = u.id
    JOIN roles r ON u.role_id = r.id
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE lr.status = 'pending' AND u.id != ? AND {$levelCase} < ?
    ORDER BY lr.created_at ASC LIMIT 100
");
$st->execute([$user['id'], $myLevel]);
$leaves = array_map(static function (array $r): array {
    $r['id'] = (int)$r['id'];
    $r['total_days'] = (float)$r['total_days'];
    return $r;
}, $st->fetchAll(PDO::FETCH_ASSOC));

$st = $pdo->prepare("
    SELECT ot.id, ot.ot_date, ot.start_time, ot.end_time, ot.hours, ot.ot_type, ot.reason, ot.ot_meal_registered, ot.created_at,
           u.full_name, u.employee_code, d.name AS department_name
    FROM overtime_requests ot
    JOIN users u ON ot.user_id = u.id
    JOIN roles r ON u.role_id = r.id
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE ot.status = 'pending' AND u.id != ? AND {$levelCase} < ?
    ORDER BY ot.ot_date ASC, ot.id ASC LIMIT 100
");
$st->execute([$user['id'], $myLevel]);
$ots = array_map(static function (array $r): array {
    $r['id'] = (int)$r['id'];
    $r['hours'] = (float)$r['hours'];
    $r['start_time'] = substr($r['start_time'], 0, 5);
    $r['end_time'] = substr($r['end_time'], 0, 5);
    $r['ot_meal_registered'] = (int)$r['ot_meal_registered'] === 1;
    return $r;
}, $st->fetchAll(PDO::FETCH_ASSOC));

mOk(['leaves' => $leaves, 'ots' => $ots]);
