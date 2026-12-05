<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
$pdo  = getDBConnection();

if (mMethod() === 'POST') {
    $id = (int)(mBody()['id'] ?? 0);
    if ($id > 0) {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$id, $user['id']]);
    } else {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0")->execute([$user['id']]);
    }
    mOk();
}

$st = $pdo->prepare("
    SELECT id, title, message, type, reference_id, is_read, created_at
    FROM notifications WHERE user_id = ?
    ORDER BY id DESC LIMIT 60
");
$st->execute([$user['id']]);
$items = array_map(static function (array $n): array {
    return [
        'id'           => (int)$n['id'],
        'title'        => $n['title'],
        'message'      => trim(strip_tags((string)$n['message'])),
        'type'         => $n['type'],
        'reference_id' => $n['reference_id'] !== null ? (int)$n['reference_id'] : null,
        'is_read'      => (int)$n['is_read'] === 1,
        'created_at'   => $n['created_at'],
    ];
}, $st->fetchAll(PDO::FETCH_ASSOC));

$st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$st->execute([$user['id']]);
mOk(['items' => $items, 'unread' => (int)$st->fetchColumn()]);
