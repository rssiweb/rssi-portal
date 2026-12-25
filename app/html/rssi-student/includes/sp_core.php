<?php
/**
 * Shared start and layout for the student portal pages.
 *
 *   require __DIR__ . '/includes/sp_core.php';
 *   sp_start('fees');                  // signed in? default password changed? may open this page? -> $SP (student, ctx, rules)
 *   sp_header('My fees', 'fees');      // <head>, top bar, side menu
 *   ... page ...
 *   sp_footer();
 *
 * Who may open which page is set by admins in rssi-member/student_portal_access.php (app/util/student_portal.php).
 */
require_once __DIR__ . "/../../../bootstrap.php";
require_once __DIR__ . "/../../../util/student_portal.php";

if (!function_exists('isLoggedIn')) {
    function isLoggedIn(string $key)
    {
        return !empty($_SESSION[$key]);
    }
}

$SP = ['student' => null, 'ctx' => null, 'rules' => null];

/** Signed-in student, or off to the sign-in page. $key: the page being opened (null = no access check). */
function sp_start(?string $key, bool $passwordCheck = true): void
{
    global $con, $SP;
    if (!isLoggedIn('sid')) {
        $_SESSION['login_redirect'] = $_SERVER['PHP_SELF'];
        header('Location: index.php');
        exit;
    }
    $s = sp_load_student($con, (string)$_SESSION['sid']);
    if (!$s) {
        unset($_SESSION['sid']);
        header('Location: index.php');
        exit;
    }
    // a password set by RSSI must be changed first
    if ($passwordCheck && (empty($s['password_updated_by']) || (!empty($s['default_pass_updated_on']) && (string)$s['password_updated_on'] < (string)$s['default_pass_updated_on']))) {
        header('Location: defaultpasswordreset.php');
        exit;
    }
    $SP['student'] = $s;
    $SP['ctx'] = sp_context($con, $s);
    $SP['rules'] = sp_rules($con);
    if ($key !== null) {
        [$ok, $why] = sp_check($con, $s, $SP['ctx'], $key, $SP['rules']);
        if (!$ok) {
            sp_header(SP_PAGES[$key][0] ?? 'Not available', $key);
            echo '<div class="card"><div class="card-body py-5 text-center"><i class="bi bi-lock" style="font-size:40px;color:var(--rm-sub)"></i>'
                . '<h2 class="h5 mt-3">This page is not available</h2><p class="text-muted mb-3">' . sp_e($why) . '</p>'
                . '<a class="btn btn-primary" href="home.php">Go to Home</a></div></div>';
            sp_footer();
            exit;
        }
    }
}

/** Pages this student may open, for the menu. */
function sp_allowed_pages(): array
{
    global $con, $SP;
    $out = [];
    foreach (SP_PAGES as $k => $p) {
        if (sp_check($con, $SP['student'], $SP['ctx'], $k, $SP['rules'])[0]) $out[$k] = $p;
    }
    return $out;
}

function sp_initials(string $name): string
{
    $p = preg_split('/\s+/', trim($name)) ?: [];
    return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
}

/** Photo (through the image proxy for Drive links) or initials. */
function sp_avatar(array $s, int $size = 36, string $class = 'sp-av'): string
{
    $photo = (string)($s['photourl'] ?? '');
    $img = '';
    if ($photo !== '') {
        $src = preg_match('~/d/([a-zA-Z0-9_-]+)~', $photo, $m) || preg_match('~[?&]id=([a-zA-Z0-9_-]+)~', $photo, $m)
            ? '../proxy_image.php?id=' . $m[1] . '&w=' . ($size * 3) . '&h=' . ($size * 3) : $photo;
        $img = '<img src="' . sp_e($src) . '" alt="" onerror="this.remove()">';
    }
    return '<span class="' . $class . '" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . round($size * .38) . 'px">' . sp_e(sp_initials((string)($s['studentname'] ?? ''))) . $img . '</span>';
}

function sp_money($v): string
{
    $v = (float)$v;
    return ($v < 0 ? '−' : '') . '₹' . number_format(abs($v), abs($v - round($v)) > 0.001 ? 2 : 0);
}

function sp_date($v, string $fmt = 'd M Y'): string
{
    $t = $v ? strtotime((string)$v) : false;
    return $t ? date($fmt, $t) : '';
}

function sp_header(string $title, ?string $active = null): void
{
    global $SP;
    $s = $SP['student'];
    $pages = $s ? sp_allowed_pages() : [];
    ?>
<!doctype html>
<html lang="en">

<head>
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?php echo sp_e($title); ?> | RSSI Student Portal</title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .sp-av { border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; display: inline-flex; align-items: center; justify-content: center; overflow: hidden; position: relative; flex: none; }
        .sp-av img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .sidebar-nav .nav-link i { font-size: 1.05rem; }
        .sp-title h1 { font-size: 1.5rem; font-weight: 700; color: #012970; margin: 0; }
        .sp-title p { color: var(--rm-sub); margin: 2px 0 0; }
        .sp-stat { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 14px 16px; background: #fff; height: 100%; }
        .sp-stat .k { font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .sp-stat .v { font-size: 1.45rem; font-weight: 700; margin-top: 2px; }
        .sp-stat .n { font-size: .84rem; color: var(--rm-sub); }
        .sp-pill { display: inline-block; font-size: .72rem; font-weight: 600; padding: 2px 9px; border-radius: 20px; background: var(--rm-soft); color: var(--rm-sub); border: 1px solid var(--rm-line); white-space: nowrap; }
        .sp-pill.ok { background: var(--rm-ok-soft); color: var(--rm-ok); border-color: transparent; }
        .sp-pill.warn { background: var(--rm-warn-soft); color: var(--rm-warn); border-color: transparent; }
        .sp-pill.bad { background: var(--rm-bad-soft); color: var(--rm-bad); border-color: transparent; }
        .sp-pill.info { background: var(--rm-brand-soft); color: var(--rm-brand); border-color: transparent; }
        .sp-list { list-style: none; margin: 0; padding: 0; }
        .sp-list li { display: flex; gap: 12px; align-items: flex-start; padding: 10px 0; border-top: 1px solid var(--rm-line); }
        .sp-list li:first-child { border-top: 0; padding-top: 2px; }
        .sp-list .ic { width: 36px; height: 36px; border-radius: 10px; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; flex: none; }
        .sp-list .t { font-weight: 600; }
        .sp-list small { display: block; color: var(--rm-sub); }
        .sp-empty { color: var(--rm-sub); font-size: .9rem; padding: 8px 0; }
        .sp-note { border-radius: var(--rm-radius); padding: 14px 16px; display: flex; gap: 12px; align-items: flex-start; }
        .sp-note i.ic { font-size: 20px; line-height: 1.2; }
        .sp-note.info { background: var(--rm-brand-soft); } .sp-note.info i.ic { color: var(--rm-brand); }
        .sp-note.warn { background: var(--rm-warn-soft); } .sp-note.warn i.ic { color: var(--rm-warn); }
        .sp-note.ok { background: var(--rm-ok-soft); } .sp-note.ok i.ic { color: var(--rm-ok); }
        .sp-note.bad { background: var(--rm-bad-soft); } .sp-note.bad i.ic { color: var(--rm-bad); }
        .sp-note h3 { font-size: 1rem; font-weight: 700; margin: 0 0 3px; }
        .sp-note p { margin: 0; }
        .table > :not(caption) > * > * { padding: .6rem .6rem; }
        .sp-table thead th { font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: var(--rm-soft); border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        @media print { #header, #sidebar, .no-print, .back-to-top { display: none !important; } #main { margin: 0 !important; padding: 0 !important; } }
    </style>
</head>

<body class="rm">
    <header id="header" class="header fixed-top d-flex align-items-center">
        <div class="d-flex align-items-center justify-content-between">
            <a href="home.php" class="logo d-flex align-items-center"><span class="d-none d-lg-block">Phoenix</span></a>
            <i class="bi bi-list toggle-sidebar-btn"></i>
        </div>
        <?php if ($s): ?>
            <nav class="header-nav ms-auto">
                <ul class="d-flex align-items-center">
                    <li class="nav-item dropdown pe-3">
                        <a class="nav-link nav-profile d-flex align-items-center pe-0" href="#" data-bs-toggle="dropdown">
                            <?php echo sp_avatar($s, 32); ?>
                            <span class="d-none d-md-block dropdown-toggle ps-2"><?php echo sp_e($s['studentname']); ?></span>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow profile">
                            <li class="dropdown-header">
                                <h6><?php echo sp_e($s['studentname']); ?></h6><span><?php echo sp_e($s['student_id']); ?> · Student</span>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item d-flex align-items-center" href="myprofile.php"><i class="bi bi-person"></i><span>My profile</span></a></li>
                            <li><a class="dropdown-item d-flex align-items-center" href="resetpassword.php"><i class="bi bi-key"></i><span>Change password</span></a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item d-flex align-items-center" href="logout.php"><i class="bi bi-box-arrow-right"></i><span>Sign out</span></a></li>
                        </ul>
                    </li>
                </ul>
            </nav>
        <?php endif; ?>
    </header>

    <?php if ($s): ?>
        <aside id="sidebar" class="sidebar">
            <ul class="sidebar-nav" id="sidebar-nav">
                <?php foreach ($pages as $k => $p): ?>
                    <li class="nav-item"><a class="nav-link <?php echo $k === $active ? '' : 'collapsed'; ?>" href="<?php echo sp_e($p[1]); ?>"><i class="bi <?php echo sp_e($p[2]); ?>"></i><span><?php echo sp_e($p[0]); ?></span></a></li>
                <?php endforeach; ?>
                <li class="nav-heading">Account</li>
                <li class="nav-item"><a class="nav-link <?php echo $active === 'password' ? '' : 'collapsed'; ?>" href="resetpassword.php"><i class="bi bi-key"></i><span>Change password</span></a></li>
                <li class="nav-item"><a class="nav-link collapsed" href="logout.php"><i class="bi bi-box-arrow-right"></i><span>Sign out</span></a></li>
            </ul>
        </aside>
    <?php endif; ?>

    <main id="main" class="main" <?php echo $s ? '' : 'style="margin-left:0"'; ?>>
    <?php
}

function sp_footer(string $extraJs = ''): void
{
    ?>
    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php echo $extraJs; ?>
</body>

</html>
<?php
}

/** Help box used on several pages. */
function sp_help(): string
{
    return '<div class="small text-muted">Questions? Talk to your centre in-charge, call <a href="tel:+917980168159">+91 7980168159</a> or email <a href="mailto:info@rssi.in">info@rssi.in</a>.</div>';
}
