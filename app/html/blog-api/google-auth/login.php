<?php
/** Checks the Google sign-in and starts a login. Returns the token that the browser sends with later requests. */
require_once __DIR__ . '/../_lib.php';

// The public ID that js/blog.js uses too. Without this check, sign-ins made for other websites would be accepted.
$clientId = getenv('GOOGLE_OAUTH_CLIENT_ID') ?: '880893711562-48c591om401pva696dnk9ffnqb9it4mm.apps.googleusercontent.com';

$credential = input()['id_token'] ?? '';
if (!is_string($credential) || $credential === '') {
    fail('Google did not send a sign-in. Please try again.');
}

try {
    $google = (new Google_Client(['client_id' => $clientId]))->verifyIdToken($credential);
} catch (Throwable $e) {
    error_log('blog login: ' . $e->getMessage());
    $google = false;
}
if (!$google) {
    fail('Google could not confirm this sign-in. Please try again.', 401);
}
if (empty($google['email']) || !filter_var($google['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    fail('This Google account has no confirmed email address.', 403);
}

$name = text($google['name'] ?? '', 100) ?: strstr($google['email'], '@', true);
$picture = $google['picture'] ?? '';

$user = row('SELECT id FROM blog_users WHERE google_id = $1', [$google['sub']])
    ?? row('SELECT id FROM blog_users WHERE LOWER(email) = LOWER($1) ORDER BY id LIMIT 1', [$google['email']]);

if ($user) {
    // Keep the name and photo that the person chose in the blog profile.
    q(
        "UPDATE blog_users SET google_id = $2, last_login = NOW(),
                name = COALESCE(NULLIF(name, ''), $3), profile_picture = COALESCE(NULLIF(profile_picture, ''), $4)
         WHERE id = $1",
        [$user['id'], $google['sub'], $name, $picture]
    );
} else {
    $user = row(
        'INSERT INTO blog_users (google_id, name, email, profile_picture, created_at, last_login)
         VALUES ($1, $2, $3, $4, NOW(), NOW()) RETURNING id',
        [$google['sub'], $name, $google['email'], $picture]
    );
}

ok([
    'token' => start_login($user['id']),
    'user' => user_out(row('SELECT u.id, u.name, u.email, u.profile_picture, u.is_admin, ' . BIO . ' FROM blog_users u WHERE u.id = $1', [$user['id']])),
]);
