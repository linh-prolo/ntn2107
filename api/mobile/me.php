<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
$pdo  = getDBConnection();

$st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$st->execute([$user['id']]);

mOk([
    'user'                 => mPublicUser($user),
    'unread_notifications' => (int)$st->fetchColumn(),
    'server_time'          => date('Y-m-d H:i:s'),
]);
