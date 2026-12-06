<?php
/**
 * Gửi thông báo đẩy cho các thông báo phát sinh trên web (duyệt đơn, phiếu lương...).
 * Chạy mỗi phút bằng cron:
 *   * * * * * /usr/bin/php /var/www/html/erp/cron/push_notifications.php
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/push_service.php';

$pdo = getDBConnection();
pushEnsureSchema($pdo);
echo date('Y-m-d H:i:s') . ' pushed: ' . pushDispatchPending($pdo, 300) . PHP_EOL;
