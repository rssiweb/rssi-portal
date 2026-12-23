<?php
/** GET: the logged-in person. POST: change the name and photo shown on their posts. */
require_once __DIR__ . '/_lib.php';

$user = need_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = input();
    $name = text($data['name'] ?? '', 100);
    if ($name === '') {
        fail('Please write your name.');
    }
    q(
        'UPDATE blog_users SET name = $2, profile_picture = COALESCE($3, profile_picture), updated_at = NOW() WHERE id = $1',
        [$user['id'], $name, image_for_db($data['picture'] ?? '')]
    );
    $user = row('SELECT id, name, email, profile_picture, is_admin FROM blog_users WHERE id = $1', [$user['id']]);
}
ok(['user' => user_out($user)]);
