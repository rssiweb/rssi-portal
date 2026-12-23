<?php
/** GET: the logged-in person. POST: change the name, photo and bio shown on their posts. */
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
    if (array_key_exists('bio', $data)) {
        q('UPDATE blog_users SET bio = $2 WHERE id = $1', [$user['id'], text($data['bio'], 400)]);
    }
    $user = row('SELECT u.id, u.name, u.email, u.profile_picture, u.is_admin, ' . BIO . ' FROM blog_users u WHERE u.id = $1', [$user['id']]);
}
ok(['user' => user_out($user)]);
