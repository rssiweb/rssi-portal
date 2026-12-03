<?php
// candidate_auth.php
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
}

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function norm_phone(string $p): string { return preg_replace('/[^0-9]/', '', $p); }
function valid_phone(string $p): bool { return (bool)preg_match('/^\d{10}$/', $p); }

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400); exit('Invalid session. Refresh and retry.');
    }
}

function flash(string $t, string $m): void { $_SESSION['flash'] = ['t'=>$t,'m'=>$m]; }
function take_flash(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash']; unset($_SESSION['flash']); return $f;
}

function require_candidate(): array {
    global $con;
    if (empty($_SESSION['candidate_id'])) { header('Location: candidate_login.php'); exit; }
    $r = pg_query_params($con, "SELECT * FROM job_seeker_data WHERE id=$1 AND is_active=TRUE",
                         [$_SESSION['candidate_id']]);
    $row = $r ? pg_fetch_assoc($r) : null;
    if (!$row) { $_SESSION = []; session_destroy(); header('Location: candidate_login.php'); exit; }
    return $row;
}

// Build absolute reset URL (adjust path if needed)
function reset_url(string $rawToken): string {
    $scheme = !empty($_SERVER['HTTPS']) ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $base   = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
    return "$scheme://$host$base/candidate_reset_password.php?token=" . urlencode($rawToken);
}