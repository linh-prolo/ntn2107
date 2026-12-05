<?php
/**
 * Gửi thông báo đẩy (push) tới app di động qua Expo Push Service.
 *
 * Mọi nơi trong ERP chỉ cần INSERT vào bảng `notifications` như cũ. Hàm
 * pushDispatchPending() quét các dòng chưa gửi (pushed_at IS NULL) và đẩy tới
 * những thiết bị đã đăng ký của người nhận. Được gọi sau mỗi request của API app
 * và từ cron/push_notifications.php (cho các thông báo phát sinh trên web).
 */

const PUSH_EXPO_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

function pushEnsureSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS mobile_api_tokens (
            id           BIGINT AUTO_INCREMENT PRIMARY KEY,
            user_id      INT NOT NULL,
            token_hash   CHAR(64) NOT NULL,
            device_name  VARCHAR(100) NULL,
            platform     VARCHAR(20) NULL,
            push_token   VARCHAR(255) NULL,
            created_at   DATETIME NOT NULL,
            last_used_at DATETIME NULL,
            revoked_at   DATETIME NULL,
            UNIQUE KEY uq_token_hash (token_hash),
            KEY idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS mobile_login_attempts (
            id         BIGINT AUTO_INCREMENT PRIMARY KEY,
            ip         VARCHAR(45) NOT NULL,
            username   VARCHAR(50) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_lookup (ip, username, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $has = $pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'pushed_at'
    ")->fetchColumn();
    if (!(int)$has) {
        // Thông báo cũ được đánh dấu là đã gửi để không bắn lại hàng loạt khi mới cài app.
        $pdo->exec("ALTER TABLE notifications ADD COLUMN pushed_at DATETIME NULL");
        $pdo->exec("UPDATE notifications SET pushed_at = created_at WHERE pushed_at IS NULL");
        $pdo->exec("ALTER TABLE notifications ADD KEY idx_pushed_at (pushed_at)");
    }
}

/**
 * Gửi các thông báo chưa đẩy. Trả về số thông báo đã xử lý.
 */
function pushDispatchPending(PDO $pdo, int $limit = 100): int {
    $rows = $pdo->query("
        SELECT id, user_id, title, message, type, reference_id
        FROM notifications
        WHERE pushed_at IS NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
        ORDER BY id ASC
        LIMIT " . max(1, min(500, $limit))
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return 0;
    }

    // Đánh dấu trước khi gửi để hai tiến trình chạy song song không gửi trùng.
    $ids  = array_map('intval', array_column($rows, 'id'));
    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $mark = $pdo->prepare("UPDATE notifications SET pushed_at = NOW() WHERE pushed_at IS NULL AND id IN ($ph)");
    $mark->execute($ids);
    if ($mark->rowCount() !== count($ids)) {
        // Có tiến trình khác vừa nhận một phần: lần chạy sau sẽ xử lý phần còn lại.
        return 0;
    }

    $userIds = array_values(array_unique(array_map('intval', array_column($rows, 'user_id'))));
    $ph      = implode(',', array_fill(0, count($userIds), '?'));
    $st      = $pdo->prepare("
        SELECT user_id, push_token FROM mobile_api_tokens
        WHERE revoked_at IS NULL AND push_token IS NOT NULL AND push_token != '' AND user_id IN ($ph)
    ");
    $st->execute($userIds);
    $tokensByUser = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $tokensByUser[(int)$t['user_id']][$t['push_token']] = true;
    }

    $messages = [];
    foreach ($rows as $n) {
        foreach (array_keys($tokensByUser[(int)$n['user_id']] ?? []) as $token) {
            $messages[] = [
                'to'    => $token,
                'title' => mb_substr((string)$n['title'], 0, 120),
                'body'  => mb_substr(trim(strip_tags((string)$n['message'])), 0, 300),
                'sound' => 'default',
                'data'  => ['notification_id' => (int)$n['id'], 'type' => (string)$n['type'], 'reference_id' => $n['reference_id']],
            ];
        }
    }

    foreach (array_chunk($messages, 100) as $chunk) {
        pushSendChunk($pdo, $chunk);
    }
    return count($rows);
}

function pushSendChunk(PDO $pdo, array $messages): void {
    if (!$messages || !function_exists('curl_init')) {
        return;
    }
    $ch = curl_init(PUSH_EXPO_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($messages, JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        error_log('push send failed: ' . $err);
        return;
    }

    // Token không còn hợp lệ (gỡ app, đổi máy) thì xóa để không gửi lại.
    $data = json_decode((string)$resp, true);
    foreach (($data['data'] ?? []) as $i => $ticket) {
        if (($ticket['status'] ?? '') === 'error' && ($ticket['details']['error'] ?? '') === 'DeviceNotRegistered') {
            $bad = $messages[$i]['to'] ?? null;
            if ($bad) {
                $pdo->prepare("UPDATE mobile_api_tokens SET push_token = NULL WHERE push_token = ?")->execute([$bad]);
            }
        }
    }
}
