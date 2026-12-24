<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

if (!isLoggedIn("tid") && !isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$is_admin = ($role === 'Admin' || $role === 'Offline Manager');
$teacher_id = $associatenumber;
$COVER_FOLDER = '17OlTCBRZBLpv-pgmsbIPBpDZkL62HaBW';
$PER_PAGE = 24;

function bk_back($msg, $ok = true)
{
    $_SESSION[$ok ? 'message' : 'error'] = $msg;
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: books.php' . ($qs ? '?' . $qs : ''));
    exit;
}

/* ------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));

    // Order a book for yourself or a student
    if (isset($_POST['place_order'])) {
        $book_id = (int)$p('book_id');
        $student_id = strtoupper($p('student_id'));
        if ($student_id !== '') {
            $chk = pg_query_params($con, "SELECT 1 FROM rssimyprofile_student WHERE student_id = $1", [$student_id]);
            if (!$chk || pg_num_rows($chk) === 0) bk_back("No student found with ID $student_id.", false);
        }
        $uid = $student_id !== '' ? $student_id : $teacher_id;
        $utype = $student_id !== '' ? 'student' : 'teacher';

        pg_query($con, 'BEGIN');
        $active = pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM book_orders WHERE user_id = $1 AND book_id = $2 AND status IN ('pending','issued')", [$uid, $book_id]), 0, 0);
        if ((int)$active > 0) { pg_query($con, 'ROLLBACK'); bk_back(($utype === 'student' ? $student_id : 'You') . ' already ' . ($utype === 'student' ? 'has' : 'have') . ' an open order for this book.', false); }
        // Take one copy only if one is free (safe if two people order at once)
        $take = pg_query_params($con, "UPDATE books SET available_copies = available_copies - 1 WHERE book_id = $1 AND status = 'available' AND available_copies > 0 RETURNING title", [$book_id]);
        if (!$take || pg_num_rows($take) === 0) { pg_query($con, 'ROLLBACK'); bk_back('Sorry, no copy of this book is free right now.', false); }
        $title = pg_fetch_result($take, 0, 0);
        $ins = pg_query_params($con, "INSERT INTO book_orders (book_id, user_id, user_type, status, ordered_by) VALUES ($1, $2, $3, 'pending', $4)", [$book_id, $uid, $utype, $teacher_id]);
        if (!$ins) { pg_query($con, 'ROLLBACK'); bk_back('Could not place the order. Please try again.', false); }
        pg_query($con, 'COMMIT');

        $ci = pg_query($con, "SELECT alt_email, fullname FROM rssimyaccount_members WHERE position = 'Centre Incharge' AND filterstatus = 'Active' AND COALESCE(alt_email, '') <> ''");
        while ($ci && ($row = pg_fetch_assoc($ci))) {
            sendEmail("book_order_placed", ["name" => $row['fullname'] ?: 'Centre Incharge', "book_id" => $book_id, "current_datetime" => date("d/m/Y g:i a")], $row['alt_email']);
        }
        bk_back("Order placed for \"$title\"" . ($utype === 'student' ? " for student $student_id" : '') . '. The centre in-charge will issue it.');
    }

    // Add / edit a book (Admin, Offline Manager)
    if (isset($_POST['add_book']) || isset($_POST['update_book'])) {
        if (!$is_admin) bk_back('Only Admins and Offline Managers can change books.', false);
        $isNew = isset($_POST['add_book']);
        $book_id = (int)$p('book_id');
        $title = $p('title');
        $author = $p('author');
        $year = $p('publication_year');
        $total = (int)$p('total_copies');
        if ($title === '' || $author === '') bk_back('Title and author are required.', false);
        if ($total < 1) bk_back('Total copies must be at least 1.', false);
        if ($year !== '' && (!ctype_digit($year) || (int)$year < 1800 || (int)$year > (int)date('Y'))) bk_back('Publication year looks wrong.', false);

        $cover = null;
        if (!empty($_FILES['cover_image']['name'])) {
            if (!str_starts_with((string)($_FILES['cover_image']['type'] ?? ''), 'image/')) bk_back('Cover must be an image file.', false);
            $cover = uploadeToDrive($_FILES['cover_image'], $COVER_FOLDER, 'cover_image_' . ($isNew ? preg_replace('/\W+/', '_', $title) : $book_id) . '_' . time());
        }
        $vals = [$title, $author, $p('isbn') ?: null, $p('publisher') ?: null, $year !== '' ? (int)$year : null, $p('category') ?: null, $total, $p('location') ?: null, $p('description') ?: null];

        if ($isNew) {
            $vals[] = $cover;
            $ok = pg_query_params($con, "INSERT INTO books (title, author, isbn, publisher, publication_year, category, total_copies, available_copies, location, description, cover_image)
                VALUES ($1, $2, $3, $4, $5, $6, $7, $7, $8, $9, $10)", $vals);
            bk_back($ok ? "\"$title\" added to the library." : 'Could not add the book.', (bool)$ok);
        }

        $cur = pg_fetch_assoc(pg_query_params($con, "SELECT total_copies, available_copies FROM books WHERE book_id = $1", [$book_id]));
        if (!$cur) bk_back('Book not found.', false);
        $avail = (int)$cur['available_copies'] + ($total - (int)$cur['total_copies']);
        $out = (int)$cur['total_copies'] - (int)$cur['available_copies'];
        if ($avail < 0) bk_back("$out copies are out with readers, so total copies can't be less than $out.", false);
        $status = $p('status') === 'unavailable' ? 'unavailable' : 'available';
        array_push($vals, $avail, $status, $cover, $book_id);
        $ok = pg_query_params($con, "UPDATE books SET title = $1, author = $2, isbn = $3, publisher = $4, publication_year = $5, category = $6, total_copies = $7,
                location = $8, description = $9, available_copies = $10, status = $11, cover_image = COALESCE($12, cover_image) WHERE book_id = $13", $vals);
        bk_back($ok ? "\"$title\" updated." : 'Could not update the book.', (bool)$ok);
    }
    bk_back('Nothing to do.', false);
}

/* ------------------------------------------------------------ data */
$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);

$search = trim((string)($_GET['search'] ?? ''));
$fAuthor = trim((string)($_GET['author'] ?? ''));
$fPublisher = trim((string)($_GET['publisher'] ?? ''));
$fCategory = trim((string)($_GET['search_category'] ?? ''));
$onlyFree = !empty($_GET['free']);
$page = max(1, (int)($_GET['page'] ?? 1));

$where = ['TRUE'];
$params = [];
$add = function ($sql, $v) use (&$where, &$params) { $params[] = $v; $where[] = str_replace('?', '$' . count($params), $sql); };
if ($search !== '') $add("(title ILIKE ? OR author ILIKE ? OR description ILIKE ? OR isbn ILIKE ?)", '%' . $search . '%');
if ($fAuthor !== '') $add('author = ?', $fAuthor);
if ($fPublisher !== '') $add('publisher = ?', $fPublisher);
if ($fCategory !== '') $add('category = ?', $fCategory);
if ($onlyFree) $where[] = "available_copies > 0 AND status <> 'unavailable'";
$W = implode(' AND ', $where);

$total = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM books WHERE $W", $params), 0, 0);
$pages = max(1, (int)ceil($total / $PER_PAGE));
$page = min($page, $pages);
$books = pg_fetch_all(pg_query_params($con, "SELECT * FROM books WHERE $W ORDER BY lower(title) LIMIT $PER_PAGE OFFSET " . (($page - 1) * $PER_PAGE), $params)) ?: [];

$col = fn($c) => array_column(pg_fetch_all(pg_query($con, "SELECT DISTINCT $c FROM books WHERE COALESCE($c, '') <> '' ORDER BY $c")) ?: [], $c);
$authors = $col('author');
$publishers = $col('publisher');
$categories = $col('category');

$stats = pg_fetch_assoc(pg_query($con, "SELECT
    (SELECT COUNT(*) FROM books) AS titles,
    (SELECT COALESCE(SUM(total_copies), 0) FROM books) AS copies,
    (SELECT COUNT(*) FROM books WHERE available_copies > 0 AND status <> 'unavailable') AS free_titles,
    (SELECT COUNT(*) FROM book_orders WHERE status = 'pending') AS pending,
    (SELECT COUNT(*) FROM book_orders WHERE status = 'issued') AS issued"));
$mine = pg_fetch_all(pg_query_params($con, "SELECT o.status, o.due_date, b.title FROM book_orders o JOIN books b ON b.book_id = o.book_id
    WHERE o.user_id = $1 AND o.status IN ('pending','issued') ORDER BY o.order_date DESC", [$teacher_id])) ?: [];

$coverId = function ($url) {
    return preg_match('#/d/([A-Za-z0-9_-]+)#', (string)$url, $m) || preg_match('#[?&]id=([A-Za-z0-9_-]+)#', (string)$url, $m) ? $m[1] : null;
};
$qs = fn($extra) => '?' . http_build_query(array_filter(array_merge($_GET, $extra), fn($v) => $v !== '' && $v !== null));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .bk-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 14px; }
        .bk-bar .form-select, .bk-bar .form-control { width: auto; }
        .bk-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 14px; }
        .bk { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); overflow: hidden; display: flex; flex-direction: column; }
        .bk-cover { height: 170px; background: var(--rm-soft); display: flex; align-items: center; justify-content: center; border-bottom: 1px solid #eef1f5; }
        .bk-cover img { max-height: 150px; max-width: 80%; object-fit: contain; border-radius: 4px; box-shadow: 0 2px 8px rgba(15, 23, 42, .12); }
        .bk-cover .ph { color: #c3cfe2; font-size: 2.6rem; }
        .bk-body { padding: 12px 14px; flex: 1; display: flex; flex-direction: column; gap: 3px; }
        .bk-title { font-weight: 650; font-size: .95rem; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .bk-author { color: var(--rm-sub); font-size: .82rem; }
        .bk-foot { display: flex; align-items: center; gap: 6px; padding: 10px 14px; border-top: 1px solid #eef1f5; }
        .bk-foot .btn { flex: 1; }
        .bk-icon { width: 32px; height: 31px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fff; color: #5f6368; display: inline-flex; align-items: center; justify-content: center; flex: none !important; }
        .bk-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
        .bk.off .bk-cover img { filter: grayscale(1); opacity: .6; }
        .bk-mine { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 14px; margin-bottom: 14px; font-size: .86rem; }
        .bk-pager { display: flex; justify-content: center; align-items: center; gap: 10px; margin-top: 18px; color: var(--rm-sub); font-size: .86rem; }
        .who { display: flex; gap: 8px; }
        .who label { flex: 1; border: 1.5px solid var(--rm-line); border-radius: 10px; padding: 9px 12px; cursor: pointer; font-weight: 600; font-size: .9rem; margin: 0; }
        .who label:has(input:checked) { border-color: var(--rm-brand); background: var(--rm-brand-soft); color: var(--rm-brand); }
        .who input { margin-right: 6px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?php if ($message): ?><div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check2-circle"></i> <?= $h($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle"></i> <?= $h($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-book"></i><div class="k">Titles</div><div class="v"><?= number_format((int)$stats['titles']) ?></div><div class="n"><?= number_format((int)$stats['copies']) ?> copies in all</div></div>
                <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Available now</div><div class="v"><?= number_format((int)$stats['free_titles']) ?></div><div class="n">Titles with a free copy</div></div>
                <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Orders waiting</div><div class="v"><?= number_format((int)$stats['pending']) ?></div><div class="n">To be issued</div></div>
                <div class="rm-stat"><i class="bi bi-arrow-up-right-square"></i><div class="k">With readers</div><div class="v"><?= number_format((int)$stats['issued']) ?></div><div class="n">Issued, not yet returned</div></div>
            </div>

            <?php if ($mine): ?>
                <div class="bk-mine"><b><i class="bi bi-bookmark"></i> Your books:</b>
                    <?php foreach ($mine as $m): ?>
                        <span><?= $h($m['title']) ?> <?= $m['status'] === 'issued' ? '<span class="rm-pill info">due ' . $h(date('d M', strtotime($m['due_date']))) . '</span>' : '<span class="rm-pill wait">waiting</span>' ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="GET" class="bk-bar">
                <input type="search" name="search" class="form-control form-control-sm" style="min-width:240px" placeholder="Search title, author, ISBN…" value="<?= $h($search) ?>">
                <?php foreach ([['author', 'All authors', $authors, $fAuthor], ['publisher', 'All publishers', $publishers, $fPublisher], ['search_category', 'All categories', $categories, $fCategory]] as [$name, $all, $opts, $cur]): if (!$opts) continue; ?>
                    <select name="<?= $name ?>" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value=""><?= $all ?></option>
                        <?php foreach ($opts as $o): ?><option value="<?= $h($o) ?>" <?= $cur === $o ? 'selected' : '' ?>><?= $h($o) ?></option><?php endforeach; ?>
                    </select>
                <?php endforeach; ?>
                <label class="form-check-label d-flex align-items-center gap-1 small"><input type="checkbox" class="form-check-input mt-0" name="free" value="1" <?= $onlyFree ? 'checked' : '' ?> onchange="this.form.submit()"> Available only</label>
                <button class="btn btn-light btn-sm"><i class="bi bi-search"></i> Search</button>
                <?php if ($search !== '' || $fAuthor !== '' || $fPublisher !== '' || $fCategory !== '' || $onlyFree): ?><a href="books.php" class="btn btn-link btn-sm">Clear</a><?php endif; ?>
                <div class="ms-auto d-flex gap-2">
                    <?php if (isLoggedIn("aid")): ?><a href="book_orders.php" class="btn btn-light btn-sm"><i class="bi bi-list-check"></i> Orders</a><?php endif; ?>
                    <?php if ($is_admin): ?><button type="button" class="btn btn-primary btn-sm" id="addBookBtn"><i class="bi bi-plus-lg"></i> Add book</button><?php endif; ?>
                </div>
            </form>

            <?php if (!$books): ?>
                <div class="rm-stat rm-empty"><i class="bi bi-journal-x"></i>No books match your search.</div>
            <?php else: ?>
                <div class="bk-grid">
                    <?php foreach ($books as $b):
                        $free = (int)$b['available_copies'] > 0 && $b['status'] !== 'unavailable';
                        $cid = $coverId($b['cover_image']);
                        $meta = array_filter([$b['publisher'], $b['publication_year']]); ?>
                        <div class="bk <?= $free ? '' : 'off' ?>">
                            <div class="bk-cover">
                                <?php if ($cid): ?><img src="../proxy_image.php?id=<?= $h($cid) ?>&amp;w=300&amp;h=400" alt="<?= $h($b['title']) ?>" loading="lazy" onerror="this.outerHTML='<i class=&quot;bi bi-book ph&quot;></i>'"><?php else: ?><i class="bi bi-book ph"></i><?php endif; ?>
                            </div>
                            <div class="bk-body">
                                <div class="bk-title" title="<?= $h($b['title']) ?>"><?= $h($b['title']) ?></div>
                                <div class="bk-author"><?= $h($b['author']) ?></div>
                                <?php if ($meta): ?><div class="rm-meta"><?= $h(implode(' · ', $meta)) ?></div><?php endif; ?>
                                <div class="mt-auto pt-2 d-flex justify-content-between align-items-center gap-2">
                                    <?php if ($b['status'] === 'unavailable'): ?><span class="rm-pill muted">Not lending</span>
                                    <?php else: ?><span class="rm-pill <?= $free ? 'ok' : 'bad' ?>"><?= (int)$b['available_copies'] ?> of <?= (int)$b['total_copies'] ?> free</span><?php endif; ?>
                                    <?php if (!empty($b['category'])): ?><span class="rm-meta text-truncate"><?= $h($b['category']) ?></span><?php endif; ?>
                                </div>
                            </div>
                            <div class="bk-foot">
                                <button type="button" class="btn btn-sm <?= $free ? 'btn-primary' : 'btn-light' ?> js-order" <?= $free ? '' : 'disabled' ?> data-id="<?= (int)$b['book_id'] ?>" data-title="<?= $h($b['title']) ?>"><?= $free ? '<i class="bi bi-bag-plus"></i> Order' : 'Not available' ?></button>
                                <?php if ($is_admin): ?>
                                    <button type="button" class="bk-icon js-edit" title="Edit book" data-book="<?= $h(json_encode(array_intersect_key($b, array_flip(['book_id', 'title', 'author', 'isbn', 'publisher', 'publication_year', 'category', 'total_copies', 'available_copies', 'location', 'description', 'status', 'cover_image'])))) ?>"><i class="bi bi-pencil"></i></button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="bk-pager">
                    <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= $h($qs(['page' => $page - 1])) ?>"><i class="bi bi-chevron-left"></i> Previous</a><?php endif; ?>
                    <span>Showing <?= ($page - 1) * $PER_PAGE + 1 ?>–<?= min($total, $page * $PER_PAGE) ?> of <?= $total ?></span>
                    <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= $h($qs(['page' => $page + 1])) ?>">Next <i class="bi bi-chevron-right"></i></a><?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- Order -->
    <div class="modal fade" id="orderModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Order book</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="book_id" id="order_book_id">
                    <p class="mb-3"><b id="order_title"></b></p>
                    <div class="who mb-3">
                        <label><input type="radio" name="for" value="me" checked>For me</label>
                        <label><input type="radio" name="for" value="student">For a student</label>
                    </div>
                    <div id="studentBox" hidden>
                        <label class="form-label" for="order_student">Student ID</label>
                        <input class="form-control" name="student_id" id="order_student" placeholder="e.g. ALKO25862" autocomplete="off">
                    </div>
                    <div class="rm-meta mt-3"><i class="bi bi-info-circle"></i> Ordered by <?= $h($fullname ?? $associatenumber) ?>. The centre in-charge is told and will issue the book.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button name="place_order" value="1" class="btn btn-primary">Place order</button></div>
            </form>
        </div>
    </div>

    <?php if ($is_admin): ?>
        <!-- Add / edit book -->
        <div class="modal fade" id="bookModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <form method="POST" enctype="multipart/form-data" class="modal-content" autocomplete="off">
                    <div class="modal-header"><h5 class="modal-title" id="bookModalTitle">Add book</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="book_id" id="f_book_id">
                        <div class="row g-3">
                            <div class="col-md-8"><label class="form-label" for="f_title">Title *</label><input class="form-control" name="title" id="f_title" required maxlength="250"></div>
                            <div class="col-md-4"><label class="form-label" for="f_author">Author *</label><input class="form-control" name="author" id="f_author" required list="authorList" maxlength="150"></div>
                            <div class="col-md-4"><label class="form-label" for="f_publisher">Publisher</label><input class="form-control" name="publisher" id="f_publisher" list="publisherList"></div>
                            <div class="col-md-4"><label class="form-label" for="f_category">Category</label><input class="form-control" name="category" id="f_category" list="categoryList" placeholder="Pick or type a new one"></div>
                            <div class="col-md-4"><label class="form-label" for="f_isbn">ISBN</label><input class="form-control" name="isbn" id="f_isbn"></div>
                            <div class="col-md-3"><label class="form-label" for="f_year">Year</label><input class="form-control" type="number" name="publication_year" id="f_year" min="1800" max="<?= date('Y') ?>"></div>
                            <div class="col-md-3"><label class="form-label" for="f_total">Total copies *</label><input class="form-control" type="number" name="total_copies" id="f_total" min="1" value="1" required><div class="form-text" id="f_out"></div></div>
                            <div class="col-md-3"><label class="form-label" for="f_location">Shelf / location</label><input class="form-control" name="location" id="f_location"></div>
                            <div class="col-md-3" id="statusBox"><label class="form-label" for="f_status">Lending</label><select class="form-select" name="status" id="f_status"><option value="available">Open for orders</option><option value="unavailable">Not lending</option></select></div>
                            <div class="col-12"><label class="form-label" for="f_desc">Description</label><textarea class="form-control" name="description" id="f_desc" rows="2"></textarea></div>
                            <div class="col-12"><label class="form-label" for="f_cover">Cover photo</label><input class="form-control" type="file" name="cover_image" id="f_cover" accept="image/*" onchange="compressImageBeforeUpload(this)"><div class="form-text" id="f_cover_now"></div></div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="bookSubmit" name="add_book" value="1">Add book</button></div>
                </form>
            </div>
        </div>
        <datalist id="authorList"><?php foreach ($authors as $o) echo '<option value="' . $h($o) . '">'; ?></datalist>
        <datalist id="publisherList"><?php foreach ($publishers as $o) echo '<option value="' . $h($o) . '">'; ?></datalist>
        <datalist id="categoryList"><?php foreach ($categories as $o) echo '<option value="' . $h($o) . '">'; ?></datalist>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/image-compressor-100kb.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        const q = (s) => document.querySelector(s);
        const orderModal = new bootstrap.Modal('#orderModal');
        document.querySelectorAll('.js-order').forEach(b => b.addEventListener('click', () => {
            q('#order_book_id').value = b.dataset.id;
            q('#order_title').textContent = b.dataset.title;
            document.querySelector('[name=for][value=me]').checked = true;
            q('#studentBox').hidden = true; q('#order_student').required = false; q('#order_student').value = '';
            orderModal.show();
        }));
        document.querySelectorAll('[name=for]').forEach(r => r.addEventListener('change', () => {
            const st = document.querySelector('[name=for]:checked').value === 'student';
            q('#studentBox').hidden = !st; q('#order_student').required = st;
            if (st) q('#order_student').focus(); else q('#order_student').value = '';
        }));

        if (q('#bookModal')) {
            const bookModal = new bootstrap.Modal('#bookModal');
            const fill = (b) => {
                const isNew = !b;
                b = b || {};
                const map = { f_book_id: 'book_id', f_title: 'title', f_author: 'author', f_publisher: 'publisher', f_category: 'category', f_isbn: 'isbn', f_year: 'publication_year', f_total: 'total_copies', f_location: 'location', f_desc: 'description', f_status: 'status' };
                for (const [id, k] of Object.entries(map)) q('#' + id).value = b[k] ?? (k === 'total_copies' ? 1 : k === 'status' ? 'available' : '');
                q('#f_cover').value = '';
                const out = isNew ? 0 : (+b.total_copies - +b.available_copies);
                q('#f_total').min = Math.max(1, out);
                q('#f_out').textContent = out > 0 ? out + ' out with readers' : '';
                q('#f_cover_now').innerHTML = b.cover_image ? 'Has a cover. Choose a file only to replace it.' : '';
                q('#statusBox').hidden = isNew;
                q('#bookModalTitle').textContent = isNew ? 'Add book' : 'Edit book';
                q('#bookSubmit').name = isNew ? 'add_book' : 'update_book';
                q('#bookSubmit').textContent = isNew ? 'Add book' : 'Save changes';
                bookModal.show();
            };
            q('#addBookBtn').addEventListener('click', () => fill(null));
            document.querySelectorAll('.js-edit').forEach(b => b.addEventListener('click', () => fill(JSON.parse(b.dataset.book))));
        }
    </script>
</body>

</html>
