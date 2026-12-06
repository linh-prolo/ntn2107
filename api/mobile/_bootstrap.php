<?php
/**
 * Khởi tạo chung cho API của app di động (/erp/api/mobile/*.php).
 *
 * - Xác thực bằng token (header X-Auth-Token hoặc Authorization: Bearer), không dùng session/cookie.
 * - Mọi phản hồi là JSON: { "ok": true, "data": ... } hoặc { "ok": false, "msg": "..." }.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../includes/push_service.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

set_exception_handler(static function (Throwable $e): void {
    error_log('mobile api error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo json_encode(['ok' => false, 'msg' => 'Lỗi hệ thống. Vui lòng thử lại sau.'], JSON_UNESCAPED_UNICODE);
});

function mSend(array $payload, int $status): never {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    http_response_code($status);
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    mFinish();
}

function mOk($data = null): never {
    mSend(['ok' => true, 'data' => $data], 200);
}

function mFail(string $msg, int $status = 400): never {
    mSend(['ok' => false, 'msg' => $msg], $status);
}

/** Trả phản hồi cho app trước, sau đó mới gửi các thông báo đẩy còn chờ. */
function mFinish(): never {
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @ob_end_flush();
        @flush();
    }
    try {
        pushDispatchPending(getDBConnection(), 50);
    } catch (Throwable $e) {
        error_log('mobile push dispatch: ' . $e->getMessage());
    }
    exit();
}

function mMethod(): string {
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/** Dữ liệu gửi lên dạng JSON. */
function mBody(): array {
    static $body = null;
    if ($body === null) {
        $raw  = file_get_contents('php://input') ?: '';
        $json = json_decode($raw, true);
        $body = is_array($json) ? $json : [];
    }
    return $body;
}

function mStr(string $key, string $default = ''): string {
    $v = mBody()[$key] ?? $default;
    return is_scalar($v) ? trim((string)$v) : $default;
}

function mRawToken(): string {
    $token = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    if ($token === '') {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (stripos($auth, 'Bearer ') === 0) {
            $token = substr($auth, 7);
        }
    }
    return trim((string)$token);
}

/**
 * Bắt buộc đăng nhập. Trả về thông tin người dùng hiện tại (kèm token_id).
 */
function mAuth(): array {
    $raw = mRawToken();
    if (!preg_match('/^[0-9a-f]{64}$/', $raw)) {
        mFail('Chưa đăng nhập.', 401);
    }
    $pdo = getDBConnection();
    $st  = $pdo->prepare("
        SELECT t.id AS token_id, u.id, u.employee_code, u.full_name, u.username, u.department_id,
               r.name AS role, r.display_name AS role_name, d.name AS department_name
        FROM mobile_api_tokens t
        JOIN users u ON u.id = t.user_id
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE t.token_hash = ? AND t.revoked_at IS NULL AND u.is_active = 1
        LIMIT 1
    ");
    $st->execute([hash('sha256', $raw)]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        mFail('Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.', 401);
    }
    $pdo->prepare("UPDATE mobile_api_tokens SET last_used_at = NOW() WHERE id = ? AND (last_used_at IS NULL OR last_used_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE))")
        ->execute([$user['token_id']]);

    $user['id']            = (int)$user['id'];
    $user['token_id']      = (int)$user['token_id'];
    $user['department_id'] = $user['department_id'] !== null ? (int)$user['department_id'] : null;
    return $user;
}

/** Các vai trò được xem màn hình duyệt đơn. */
function mIsApprover(array $user): bool {
    return in_array($user['role'], ['production', 'manager', 'accountant', 'director'], true);
}

function mPublicUser(array $user): array {
    return [
        'id'              => $user['id'],
        'employee_code'   => $user['employee_code'],
        'full_name'       => $user['full_name'],
        'username'        => $user['username'],
        'role'            => $user['role'],
        'role_name'       => $user['role_name'],
        'department_name' => $user['department_name'] ?? null,
        'is_approver'     => mIsApprover($user),
    ];
}

function mValidDate(string $date): bool {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

pushEnsureSchema(getDBConnection());
