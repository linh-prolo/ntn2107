<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
if (mMethod() !== 'POST') {
    mFail('Phương thức không hợp lệ.', 405);
}

$pushToken = mStr('push_token');
if ($pushToken !== '' && !preg_match('/^Expo(nent)?PushToken\[[A-Za-z0-9_\-]+\]$/', $pushToken)) {
    mFail('Mã nhận thông báo không hợp lệ.');
}

$pdo = getDBConnection();
if ($pushToken !== '') {
    // Một thiết bị chỉ nhận thông báo cho tài khoản đang đăng nhập trên nó.
    $pdo->prepare("UPDATE mobile_api_tokens SET push_token = NULL WHERE push_token = ? AND id != ?")
        ->execute([$pushToken, $user['token_id']]);
}
$platform = mStr('platform');
$pdo->prepare("UPDATE mobile_api_tokens SET push_token = ?, platform = COALESCE(?, platform) WHERE id = ?")
    ->execute([$pushToken !== '' ? $pushToken : null, in_array($platform, ['ios', 'android'], true) ? $platform : null, $user['token_id']]);
mOk();
