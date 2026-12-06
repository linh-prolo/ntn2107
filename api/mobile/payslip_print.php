<?php
/**
 * Trả về trang phiếu lương chi tiết (HTML, cùng mẫu với modules/payroll/slip_print.php)
 * của chính người dùng cho một kỳ lương, để app hiển thị và in.
 */
require_once __DIR__ . '/_bootstrap.php';

$user     = mAuth();
$periodId = (int)($_GET['period_id'] ?? 0);

$st = getDBConnection()->prepare("
    SELECT ps.id
    FROM payroll_slips ps
    JOIN payroll_periods pp ON ps.period_id = pp.id
    WHERE ps.user_id = ? AND ps.period_id = ? AND pp.status IN ('approved', 'locked')
    LIMIT 1
");
$st->execute([$user['id'], $periodId]);
$slipId = (int)$st->fetchColumn();
if ($slipId <= 0) {
    mFail('Không tìm thấy phiếu lương.', 404);
}

define('SLIP_PRINT_API_USER_ID', $user['id']);
define('SLIP_PRINT_API_SLIP_ID', $slipId);

header('Content-Type: text/html; charset=utf-8');
require __DIR__ . '/../../modules/payroll/slip_print.php';
exit();
