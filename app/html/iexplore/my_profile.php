<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
require_once __DIR__ . "/../../util/iexplore_media.php";

if (!isLoggedIn("eid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}

validation();

$user_id = $id;
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$hasPhotoCol = qb_has_col($con, 'test_users', 'photo');

function mp_flash($kind, $text)
{
    $_SESSION['mp_flash'] = [$kind, $text];
    header('Location: my_profile.php');
    exit;
}

/* ---------- Changes ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'contact') {
        $c = preg_replace('/\D/', '', (string) ($_POST['contact'] ?? ''));
        if (strlen($c) === 12 && str_starts_with($c, '91')) $c = substr($c, 2);
        if (strlen($c) === 11 && $c[0] === '0') $c = substr($c, 1);
        if (!preg_match('/^[6-9]\d{9}$/', $c)) mp_flash('danger', 'Enter a valid 10-digit mobile number.');
        $ok = pg_query_params($con, "UPDATE test_users SET contact = $1 WHERE id = $2", [$c, $user_id]);
        mp_flash($ok ? 'success' : 'danger', $ok ? 'Contact number saved.' : 'Could not save the number. Please try again.');
    }

    if ($action === 'photo') {
        if (!$hasPhotoCol) mp_flash('danger', 'Photo upload is not ready yet. Please try again later.');
        [$ok, $err, $mime] = qb_check_image($_FILES['photo'] ?? null);
        if (!$ok) mp_flash('danger', $err);
        if (!$mime) mp_flash('warning', 'Choose a photo first.');
        try {
            $link = qb_upload_image($_FILES['photo'], $mime, 'iexplore_photo_' . preg_replace('/\W/', '', (string) $user_id) . '_' . date('Ymd_His'));
        } catch (Throwable $t) {
            error_log('iexplore photo upload: ' . $t->getMessage());
            mp_flash('danger', 'The photo could not be uploaded. Please try again.');
        }
        pg_query_params($con, "UPDATE test_users SET photo = $1, photo_updated_at = now() WHERE id = $2", [$link, $user_id]);
        mp_flash('success', 'Your photo was updated. It shows on iExplore straight away.');
    }

    if ($action === 'remove_photo' && $hasPhotoCol) {
        pg_query_params($con, "UPDATE test_users SET photo = NULL, photo_updated_at = now() WHERE id = $1", [$user_id]);
        mp_flash('success', iex_record_photo($con, (string) $email, 60)['url'] !== '' ? 'Done. Your RSSI record photo is back on iExplore.' : 'The photo you uploaded was removed.');
    }

    if ($action === 'show_photo' && $hasPhotoCol) {
        $v = !empty($_POST['show']) ? 'true' : 'false';
        pg_query_params($con, "UPDATE test_users SET show_photo = $1 WHERE id = $2", [$v, $user_id]);
        mp_flash('success', $v === 'true' ? 'Other learners can now see your photo on the tests you took.' : 'Your photo is now hidden from other learners.');
    }
    mp_flash('warning', 'Nothing was changed.');
}

$flash = $_SESSION['mp_flash'] ?? null;
unset($_SESSION['mp_flash']);

/* ---------- Data ---------- */
$user = pg_fetch_assoc(pg_query_params($con, "SELECT name, email, contact, created_at, user_type FROM test_users WHERE id = $1", [$user_id]) ?: null);
if (!$user) {
    echo "User not found.";
    exit;
}
$photo = iex_user_photo($con, (string) $user['email'], 400);
$record = $photo['own'] ? iex_record_photo($con, (string) $user['email'], 120) : ['url' => '', 'source' => ''];
$recordName = $record['source'] === 'member' ? 'RSSI staff photo' : 'RSSI application photo';
$stats = pg_fetch_assoc(pg_query_params($con, "
    SELECT COUNT(*) AS taken, COUNT(*) FILTER (WHERE s.status = 'submitted') AS done, COUNT(DISTINCT ue.exam_id) AS exams
    FROM test_user_exams ue JOIN test_user_sessions s ON s.user_exam_id = ue.id
    WHERE ue.user_id = $1", [$user_id])) ?: ['taken' => 0, 'done' => 0, 'exams' => 0];

$typeLabel = ['rssi-member' => 'RSSI team member', 'tap' => 'RSSI applicant', 'iexplore' => 'iExplore learner'][$user['user_type'] ?? ''] ?? 'iExplore learner';
$sourceLabel = ['own' => 'Uploaded by you on iExplore', 'member' => 'From your RSSI staff profile', 'applicant' => 'From your RSSI application'][$photo['source']] ?? '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../img/favicon.ico" rel="icon">
    <style>
        .pf { --ink: #1f2937; --sub: #6b7280; --line: #e5e9f0; --brand: #2f6fed; --brand-soft: #eef3ff; color: var(--ink); max-width: 880px; }
        .pf .box { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 22px 24px; margin-bottom: 18px; }
        .pf .hero { display: flex; flex-wrap: wrap; gap: 24px; align-items: center; }
        .pf .ava { position: relative; width: 132px; height: 132px; flex: none; }
        .pf .ava .pic { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; border: 4px solid #fff; box-shadow: 0 4px 18px rgba(20, 40, 80, .15); background: #f3f5f8; }
        .pf .ava .ini { width: 100%; height: 100%; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 2.6rem; font-weight: 700; color: #2f4a80; border: 4px solid #fff; box-shadow: 0 4px 18px rgba(20, 40, 80, .15); }
        .pf .ava .cam { position: absolute; right: 2px; bottom: 6px; width: 38px; height: 38px; border-radius: 50%; border: 3px solid #fff; background: var(--brand); color: #fff; display: flex; align-items: center; justify-content: center; cursor: pointer; }
        .pf .ava.loading .pic { opacity: .4; }
        .pf h1 { font-size: 1.5rem; font-weight: 700; margin: 0; }
        .pf .muted { color: var(--sub); }
        .pf .tag { display: inline-block; border-radius: 20px; padding: 2px 10px; font-size: .78rem; font-weight: 600; background: var(--brand-soft); color: #1d4ab0; }
        .pf .src { font-size: .8rem; color: var(--sub); margin-top: 6px; }
        .pf .b { border: 1px solid var(--line); background: #fff; border-radius: 10px; padding: 7px 13px; font-weight: 600; font-size: .86rem; color: var(--ink); text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
        .pf .b:hover { background: #f5f7fb; }
        .pf .b.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
        .pf .b.danger { color: #b42318; }
        .pf .b img.rec { width: 20px; height: 20px; border-radius: 50%; object-fit: cover; }
        .pf dl { display: grid; grid-template-columns: 170px 1fr; gap: 12px 16px; margin: 0; font-size: .94rem; }
        .pf dt { color: var(--sub); font-weight: 500; }
        .pf dd { margin: 0; word-break: break-word; }
        @media (max-width: 575px) { .pf dl { grid-template-columns: 1fr; gap: 2px; } .pf dd { margin-bottom: 10px; } }
        .pf .tiles { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .pf .tile { border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; text-decoration: none; color: var(--ink); display: block; }
        .pf .tile:hover { background: #f7f9fc; }
        .pf .tile .v { font-size: 1.4rem; font-weight: 700; }
        .pf .tile .k { font-size: .78rem; color: var(--sub); }
        .pf h5 { font-size: 1rem; font-weight: 700; margin: 0 0 14px; }
        .crop-wrap { position: relative; width: 280px; height: 280px; margin: 0 auto; border-radius: 50%; overflow: hidden; background: #f0f2f6; touch-action: none; cursor: grab; }
        .crop-wrap img { position: absolute; left: 0; top: 0; transform-origin: 0 0; user-select: none; -webkit-user-drag: none; }
    </style>
</head>

<body>
    <?php include 'header.php'; ?>
    <main class="container py-4 pf">
        <?php if ($flash): ?>
            <div class="alert alert-<?= $e($flash[0]) ?> alert-dismissible"><?= $e($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>

        <div class="box">
            <div class="hero">
                <div class="ava" id="ava">
                    <?php if ($photo['url']): ?>
                        <img class="pic" src="<?= $e($photo['url']) ?>" alt="Your photo" onerror="this.replaceWith(Object.assign(document.createElement('div'),{className:'ini',textContent:<?= $e(json_encode(iex_initials($user['name']))) ?>,style:'background:<?= iex_avatar_color($user['name']) ?>'}))">
                    <?php else: ?>
                        <div class="ini" style="background:<?= iex_avatar_color($user['name']) ?>"><?= $e(iex_initials($user['name'])) ?></div>
                    <?php endif; ?>
                    <?php if ($hasPhotoCol): ?><label class="cam" for="photoInput" title="Change photo"><i class="bi bi-camera-fill"></i></label><?php endif; ?>
                </div>
                <div class="flex-grow-1">
                    <h1><?= $e($user['name']) ?></h1>
                    <div class="muted"><?= $e($user['email']) ?></div>
                    <div class="mt-2"><span class="tag"><?= $e($typeLabel) ?></span></div>
                    <?php if ($hasPhotoCol): ?>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <label class="b primary mb-0" for="photoInput" style="cursor:pointer"><i class="bi bi-upload"></i> <?= $photo['url'] ? 'Change photo' : 'Upload a photo' ?></label>
                            <?php if ($photo['own'] && $record['url']): ?>
                                <form method="post" onsubmit="return confirm('Go back to your <?= $e($recordName) ?>? The photo you uploaded here will be removed.')">
                                    <input type="hidden" name="action" value="remove_photo">
                                    <button class="b" title="Show your <?= $e($recordName) ?> again"><img class="rec" src="<?= $e($record['url']) ?>" alt="" onerror="this.remove()"> Use my <?= $e($recordName) ?></button>
                                </form>
                            <?php elseif ($photo['own']): ?>
                                <form method="post" onsubmit="return confirm('Remove the photo you uploaded?')"><input type="hidden" name="action" value="remove_photo"><button class="b danger"><i class="bi bi-trash"></i> Remove photo</button></form>
                            <?php endif; ?>
                        </div>
                        <div class="src">
                            <?= $sourceLabel ? $e($sourceLabel) . '. ' : 'No photo yet. ' ?>
                            <?= $photo['own'] ? '' : 'A photo you upload here is used only on iExplore and does not change your RSSI records.' ?>
                            <?= $photo['own'] && $record['url'] ? 'Your ' . $e($recordName) . ' is kept, and you can switch back to it at any time.' : '' ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-md-7">
                <div class="box h-100">
                    <h5>Your details</h5>
                    <dl>
                        <dt>Name</dt><dd><?= $e($user['name']) ?></dd>
                        <dt>Email</dt><dd><?= $e($user['email']) ?></dd>
                        <dt>User ID</dt><dd><?= $e($user_id) ?></dd>
                        <dt>Mobile number</dt>
                        <dd>
                            <span id="cView"><?= $user['contact'] ? $e($user['contact']) : '<span class="muted">Not added</span>' ?>
                                <button type="button" class="btn btn-link btn-sm p-0 ms-2" onclick="document.getElementById('cView').classList.add('d-none');document.getElementById('cEdit').classList.replace('d-none','d-flex');document.getElementById('contact').focus()"><?= $user['contact'] ? 'Change' : 'Add' ?></button></span>
                            <form method="post" id="cEdit" class="d-none gap-2">
                                <input type="hidden" name="action" value="contact">
                                <input type="tel" class="form-control form-control-sm" id="contact" name="contact" value="<?= $e($user['contact']) ?>" inputmode="numeric" maxlength="14" placeholder="10-digit number" required style="max-width:180px">
                                <button class="b primary">Save</button>
                            </form>
                        </dd>
                        <dt>Account type</dt><dd><?= $e($typeLabel) ?></dd>
                        <dt>Member since</dt><dd><?= $user['created_at'] ? $e(date('d M Y', strtotime($user['created_at']))) : '—' ?></dd>
                    </dl>
                </div>
            </div>
            <div class="col-md-5">
                <div class="box">
                    <h5>Your learning</h5>
                    <div class="tiles">
                        <a class="tile" href="my_exam.php"><div class="v"><?= (int) $stats['taken'] ?></div><div class="k">Attempts</div></a>
                        <a class="tile" href="my_exam.php"><div class="v"><?= (int) $stats['done'] ?></div><div class="k">Completed</div></a>
                        <a class="tile" href="my_exam.php"><div class="v"><?= (int) $stats['exams'] ?></div><div class="k">Different tests</div></a>
                    </div>
                    <a href="home.php" class="b primary w-100 justify-content-center mt-3"><i class="bi bi-plus-lg"></i> Take a test</a>
                </div>
                <?php if ($hasPhotoCol): ?>
                    <div class="box">
                        <h5>Privacy</h5>
                        <form method="post" id="showForm">
                            <input type="hidden" name="action" value="show_photo">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="showPhoto" name="show" value="1" <?= $photo['show'] && $photo['own'] ? 'checked' : '' ?> <?= $photo['own'] ? '' : 'disabled' ?> onchange="this.form.submit()">
                                <label class="form-check-label <?= $photo['own'] ? '' : 'muted' ?>" for="showPhoto">Show my photo to other learners</label>
                            </div>
                            <?php if ($photo['own']): ?>
                                <div class="small muted mt-1">When on, your photo may appear in the small row of faces on tests you have taken. Your RSSI record photo is never shown to others.</div>
                            <?php else: ?>
                                <div class="small muted mt-1"><i class="bi bi-info-circle me-1"></i>Upload a photo on iExplore to share it with other learners. Your RSSI record photo is never shown to others<?= $photo['url'] ? ' (only you see it, on your profile and in your exams)' : '' ?>.</div>
                            <?php endif; ?>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <!-- Choose the part of the photo to keep -->
    <?php if ($hasPhotoCol): ?>
        <input type="file" id="photoInput" accept="image/jpeg,image/png,image/webp" hidden>
        <div class="modal fade" id="cropModal" tabindex="-1" data-bs-backdrop="static">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="post" enctype="multipart/form-data" id="photoForm">
                    <input type="hidden" name="action" value="photo">
                    <div class="modal-header"><h5 class="modal-title">Your photo</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <div class="crop-wrap" id="cropWrap"><img id="cropImg" alt="Photo to crop"></div>
                        <input type="range" class="form-range mt-3" id="cropZoom" min="1" max="3" step="0.01" value="1" aria-label="Zoom">
                        <div class="small text-muted text-center">Drag to move · slide to zoom. A clear photo of your face works best.</div>
                        <input type="file" name="photo" id="photoField" hidden>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="photoSave">Save photo</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php include 'footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            const input = document.getElementById('photoInput');
            if (!input) return;
            const wrap = document.getElementById('cropWrap'), img = document.getElementById('cropImg'), zoom = document.getElementById('cropZoom');
            const S = 280; // crop circle size on screen
            let base = 1, x = 0, y = 0, drag = null;
            const modal = () => bootstrap.Modal.getOrCreateInstance(document.getElementById('cropModal'));
            function clamp() {
                const k = base * zoom.value, w = img.naturalWidth * k, h = img.naturalHeight * k;
                x = Math.min(0, Math.max(S - w, x));
                y = Math.min(0, Math.max(S - h, y));
                img.style.transform = `translate(${x}px, ${y}px) scale(${k})`;
            }
            input.addEventListener('change', () => {
                const f = input.files[0];
                if (!f) return;
                if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { alert('Choose a JPG, PNG or WEBP photo.'); return; }
                img.onload = () => {
                    base = S / Math.min(img.naturalWidth, img.naturalHeight);
                    zoom.value = 1;
                    img._k = base;
                    x = (S - img.naturalWidth * base) / 2;
                    y = (S - img.naturalHeight * base) / 2;
                    clamp();
                    modal().show();
                };
                img.src = URL.createObjectURL(f);
                input.value = '';
            });
            zoom.addEventListener('input', () => {
                const old = img._k || base, k = base * zoom.value;
                x = S / 2 - (S / 2 - x) * k / old;
                y = S / 2 - (S / 2 - y) * k / old;
                img._k = k;
                clamp();
            });
            wrap.addEventListener('pointerdown', e => { drag = { sx: e.clientX - x, sy: e.clientY - y }; wrap.setPointerCapture(e.pointerId); });
            wrap.addEventListener('pointermove', e => { if (!drag) return; x = e.clientX - drag.sx; y = e.clientY - drag.sy; clamp(); });
            wrap.addEventListener('pointerup', () => drag = null);
            document.getElementById('photoForm').addEventListener('submit', async ev => {
                ev.preventDefault();
                const btn = document.getElementById('photoSave');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                // Cut out the square shown in the circle, 600 x 600 pixels
                const k = base * zoom.value, c = document.createElement('canvas');
                c.width = c.height = 600;
                const ctx = c.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, 600, 600);
                ctx.drawImage(img, -x / k, -y / k, S / k, S / k, 0, 0, 600, 600);
                const blob = await new Promise(ok => c.toBlob(ok, 'image/jpeg', 0.9));
                const dt = new DataTransfer();
                dt.items.add(new File([blob], 'photo.jpg', { type: 'image/jpeg' }));
                document.getElementById('photoField').files = dt.files;
                ev.target.submit();
            });
        })();
    </script>
</body>

</html>
