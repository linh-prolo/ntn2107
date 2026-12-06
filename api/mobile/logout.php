<?php
require_once __DIR__ . '/_bootstrap.php';

$user = mAuth();
getDBConnection()->prepare("UPDATE mobile_api_tokens SET revoked_at = NOW(), push_token = NULL WHERE id = ?")
    ->execute([$user['token_id']]);
mOk();
