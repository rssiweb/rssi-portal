<?php
/** Ends this login. With {"everywhere": true} it also signs the person out on all other devices. */
require_once __DIR__ . '/../_lib.php';

$data = input();
if ($user = current_user()) {
    if (!empty($data['everywhere'])) {
        q('DELETE FROM blog_sessions WHERE user_id = $1', [$user['id']]);
    } else {
        q('DELETE FROM blog_sessions WHERE token_hash = $1', [hash('sha256', login_token())]);
    }
}
ok();
