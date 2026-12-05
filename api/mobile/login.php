<?php
require_once __DIR__ . '/_bootstrap.php';

if (mMethod() !== 'POST') {
    mFail('Phương thức không hợp lệ.', 405);
}

$username = mStr('username');
$password = (string)(mBody()['password'] ?? '');
if ($username === '' || $password === '') {
    mFail('Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu.');
}

$pdo = getDBConnection();
$ip  = getClientIp();

// Chống dò mật khẩu: tối đa 8 lần sai trong 15 phút cho mỗi cặp IP + tên đăng nhập.
$st = $pdo->prepare("SELECT COUNT(*) FROM mobile_login_attempts WHERE ip = ? AND username = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
$st->execute([$ip, mb_substr($username, 0, 50)]);
if ((int)$st->fetchColumn() >= 8) {
    mFail('Bạn đã nhập sai quá nhiều lần. Vui lòng thử lại sau 15 phút.', 429);
}

$st = $pdo->prepare("
    SELECT u.id, u.employee_code, u.full_name, u.username, u.password_hash, u.is_active, u.department_id,
           r.name AS role, r.display_name AS role_name, d.name AS department_name
    FROM users u
    JOIN roles r ON u.role_id = r.id
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.username = ? OR u.employee_code = ?
    LIMIT 1
");
$st->execute([$username, $username]);
$user = $st->fetch(PDO::FETCH_ASSOC);

if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
    $pdo->prepare("INSERT INTO mobile_login_attempts (ip, username, created_at) VALUES (?, ?, NOW())")
        ->execute([$ip, mb_substr($username, 0, 50)]);
    mFail('Tên đăng nhập hoặc mật khẩu không đúng.', 401);
}

$pdo->prepare("DELETE FROM mobile_login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY) OR (ip = ? AND username = ?)")
    ->execute([$ip, mb_substr($username, 0, 50)]);

$token    = bin2hex(random_bytes(32));
$platform = mStr('platform');
$pdo->prepare("INSERT INTO mobile_api_tokens (user_id, token_hash, device_name, platform, created_at, last_used_at) VALUES (?, ?, ?, ?, NOW(), NOW())")
    ->execute([
        $user['id'],
        hash('sha256', $token),
        mb_substr(mStr('device_name'), 0, 100) ?: null,
        in_array($platform, ['ios', 'android'], true) ? $platform : null,
    ]);

$user['id'] = (int)$user['id'];
mOk(['token' => $token, 'user' => mPublicUser($user)]);
