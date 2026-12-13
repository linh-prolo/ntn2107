<?php
/**
 * Bot báo cáo chạy định kỳ: mỗi ngày lập báo cáo ngày, riêng thứ Hai lập thêm báo cáo tuần.
 * Thêm vào cron của máy chủ, ví dụ chạy lúc 7 giờ sáng hằng ngày:
 *   0 7 * * * /usr/bin/php /đường-dẫn/erp/cron/report_bot.php
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
date_default_timezone_set('Asia/Ho_Chi_Minh');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/report_bot.php';

$pdo = getDBConnection();
$id  = botRun($pdo, 'daily');
echo date('Y-m-d H:i:s') . " daily report #{$id}" . PHP_EOL;

if ((int)date('N') === 1) {
    $id = botRun($pdo, 'weekly');
    echo date('Y-m-d H:i:s') . " weekly report #{$id}" . PHP_EOL;
}
