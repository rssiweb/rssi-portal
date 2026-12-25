<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('library');
$s = $SP['student'];
$sid = (string)$s['student_id'];

/* A request is the same as when a teacher orders a book for a student (rssi-member/books.php):
   one copy is set aside (pending) and the centre in-charge issues it. */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['request_book'])) {
    $back = function ($ok, $msg) {
        $_SESSION['lib_flash'] = [$ok, $msg];
        header('Location: library.php' . (isset($_GET['q']) ? '?' . http_build_query(['q' => $_GET['q']]) : ''));
        exit;
    };
    $bookId = (int)($_POST['book_id'] ?? 0);
    pg_query($con, 'BEGIN');
    $open = pg_query_params($con, "SELECT COUNT(*) FROM book_orders WHERE user_id = $1 AND book_id = $2 AND status IN ('pending','issued')", [$sid, $bookId]);
    if ($open && (int)pg_fetch_result($open, 0, 0) > 0) { pg_query($con, 'ROLLBACK'); $back(false, 'You already have this book, or a request for it.'); }
    $take = pg_query_params($con, "UPDATE books SET available_copies = available_copies - 1 WHERE book_id = $1 AND status = 'available' AND available_copies > 0 RETURNING title", [$bookId]);
    if (!$take || pg_num_rows($take) === 0) { pg_query($con, 'ROLLBACK'); $back(false, 'Sorry, no copy of this book is free right now.'); }
    $title = pg_fetch_result($take, 0, 0);
    $ins = pg_query_params($con, "INSERT INTO book_orders (book_id, user_id, user_type, status, ordered_by) VALUES ($1, $2, 'student', 'pending', $2)", [$bookId, $sid]);
    if (!$ins) { pg_query($con, 'ROLLBACK'); $back(false, 'Your request could not be saved. Please try again.'); }
    pg_query($con, 'COMMIT');
    try {
        require_once __DIR__ . '/../../util/email.php';
        $ci = pg_query($con, "SELECT alt_email, fullname FROM rssimyaccount_members WHERE position = 'Centre Incharge' AND filterstatus = 'Active' AND COALESCE(alt_email, '') <> ''");
        while ($ci && ($row = pg_fetch_assoc($ci))) {
            sendEmail("book_order_placed", ["name" => $row['fullname'] ?: 'Centre Incharge', "book_id" => $bookId, "current_datetime" => date("d/m/Y g:i a")], $row['alt_email']);
        }
    } catch (Throwable $e) {
        error_log('[student library] email: ' . $e->getMessage());
    }
    $back(true, "Requested \"$title\". Collect it from your centre once it is issued.");
}
$flash = $_SESSION['lib_flash'] ?? null;
unset($_SESSION['lib_flash']);

$q = trim((string)($_GET['q'] ?? ''));
$cat = trim((string)($_GET['cat'] ?? ''));
$cats = array_column(spd_rows($con, "SELECT DISTINCT category FROM books WHERE COALESCE(category, '') <> '' AND COALESCE(status, 'available') <> 'removed' ORDER BY 1"), 'category');
$params = [];
$where = ["COALESCE(b.status, 'available') <> 'removed'"];
if ($q !== '') { $params[] = '%' . addcslashes($q, '%_\\') . '%'; $where[] = "CONCAT_WS(' ', b.title, b.author, b.isbn, b.publisher) ILIKE $" . count($params); }
if ($cat !== '') { $params[] = $cat; $where[] = 'b.category = $' . count($params); }
$books = spd_rows($con, "SELECT b.book_id, b.title, b.author, b.category, b.publisher, b.available_copies, b.total_copies, b.cover_image, b.status, b.location
                         FROM books b WHERE " . implode(' AND ', $where) . " ORDER BY (b.available_copies > 0) DESC, b.title LIMIT 120", $params);
$mine = spd_books($con, $sid);
$openIds = array_column(array_filter($mine, fn($o) => in_array($o['status'], ['pending', 'issued'], true)), 'book_id');
$fines = array_sum(array_map(fn($o) => $o['status'] === 'returned' && $o['fine_settled'] !== 't' ? (float)$o['fine_amount'] : 0, $mine));
$cover = function ($url) {
    $url = (string)$url;
    if ($url === '') return '';
    if (preg_match('~/d/([a-zA-Z0-9_-]+)~', $url, $m) || preg_match('~[?&]id=([a-zA-Z0-9_-]+)~', $url, $m)) return '../proxy_image.php?id=' . $m[1] . '&w=300&h=400';
    return $url;
};

sp_header('Library', 'library');
?>
<style>
    .lb-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 14px; }
    .lb-book { border: 1px solid var(--rm-line); border-radius: 12px; overflow: hidden; background: #fff; display: flex; flex-direction: column; }
    .lb-cover { aspect-ratio: 3 / 4; background: var(--rm-soft); position: relative; display: flex; align-items: center; justify-content: center; color: var(--rm-sub); font-size: 2rem; }
    .lb-cover img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .lb-body { padding: 10px 12px; display: flex; flex-direction: column; gap: 4px; flex: 1; }
    .lb-body b { font-size: .92rem; line-height: 1.25; }
    .lb-body small { color: var(--rm-sub); }
    .lb-body form, .lb-body .lb-act { margin-top: auto; padding-top: 6px; }
</style>
<div class="sp-title mb-3">
    <h1>Library</h1>
    <p>Find a book and request it. Your centre in-charge issues it and tells you the return date.</p>
</div>
<?php if ($flash): ?>
    <div class="alert alert-<?php echo $flash[0] ? 'success' : 'warning'; ?> alert-dismissible"><i class="bi <?php echo $flash[0] ? 'bi-check2-circle' : 'bi-exclamation-triangle'; ?>"></i> <?php echo sp_e($flash[1]); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <h5 class="card-title">My books</h5>
        <?php if ($fines > 0.5): ?>
            <div class="sp-note warn mb-2"><i class="bi bi-cash-coin ic"></i><div><p>You have a late-return fine of <b><?php echo sp_money($fines); ?></b>. Please pay it at your centre.</p></div></div>
        <?php endif; ?>
        <?php if (!$mine): ?>
            <div class="sp-empty">You have not borrowed any books yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table sp-table mb-0">
                    <thead><tr><th>Book</th><th>Status</th><th>Issued</th><th>Return by</th><th>Returned</th></tr></thead>
                    <tbody>
                        <?php foreach ($mine as $o):
                            $pill = $o['status'] === 'pending' ? ['info', 'Requested'] : ($o['status'] === 'issued' ? ($o['overdue'] ? ['bad', 'Overdue'] : ['ok', 'With you']) : ['', 'Returned']); ?>
                            <tr>
                                <td><b><?php echo sp_e($o['title']); ?></b><?php echo $o['author'] ? '<br><small class="text-muted">' . sp_e($o['author']) . '</small>' : ''; ?></td>
                                <td><span class="sp-pill <?php echo $pill[0]; ?>"><?php echo $pill[1]; ?></span><?php echo $o['status'] === 'pending' ? '<br><small class="text-muted">Collect from your centre</small>' : ''; ?></td>
                                <td><?php echo sp_e(sp_date($o['issue_date']) ?: '—'); ?></td>
                                <td class="<?php echo $o['overdue'] ? 'text-danger fw-semibold' : ''; ?>"><?php echo sp_e(sp_date($o['due_date']) ?: '—'); ?></td>
                                <td><?php echo sp_e(sp_date($o['return_date']) ?: '—'); ?><?php echo (float)$o['fine_amount'] > 0 ? '<br><small class="text-danger">Fine ' . sp_money($o['fine_amount']) . ($o['fine_settled'] === 't' ? ' (paid)' : '') . '</small>' : ''; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <h5 class="card-title">Find a book <span>· <?php echo count($books); ?> shown</span></h5>
        <form class="row g-2 mb-3" method="get">
            <div class="col-md-6"><input class="form-control" type="search" name="q" value="<?php echo sp_e($q); ?>" placeholder="Title, author or ISBN"></div>
            <div class="col-md-4">
                <select class="form-select" name="cat" onchange="this.form.submit()">
                    <option value="">All categories</option>
                    <?php foreach ($cats as $c): ?><option <?php echo $c === $cat ? 'selected' : ''; ?>><?php echo sp_e($c); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-outline-primary w-100"><i class="bi bi-search"></i> Search</button></div>
        </form>
        <?php if (!$books): ?>
            <div class="sp-empty">No books found<?php echo $q !== '' || $cat !== '' ? ' for this search' : ''; ?>.</div>
        <?php else: ?>
            <div class="lb-grid">
                <?php foreach ($books as $b): $free = (int)$b['available_copies'] > 0 && ($b['status'] ?? 'available') === 'available'; $img = $cover($b['cover_image']); ?>
                    <div class="lb-book">
                        <div class="lb-cover"><i class="bi bi-book"></i><?php if ($img): ?><img src="<?php echo sp_e($img); ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></div>
                        <div class="lb-body">
                            <b><?php echo sp_e($b['title']); ?></b>
                            <small><?php echo sp_e($b['author'] ?: ''); ?></small>
                            <small><?php echo sp_e(trim(($b['category'] ?: '') . ($b['location'] ? ' · ' . $b['location'] : ''), ' ·')); ?></small>
                            <?php if (in_array($b['book_id'], $openIds)): ?>
                                <div class="lb-act"><span class="sp-pill ok">Already yours / requested</span></div>
                            <?php elseif ($free): ?>
                                <form method="post" onsubmit="const b = this.querySelector('button'); setTimeout(() => b.disabled = true, 0);">
                                    <input type="hidden" name="request_book" value="1">
                                    <input type="hidden" name="book_id" value="<?php echo (int)$b['book_id']; ?>">
                                    <button class="btn btn-sm btn-primary w-100"><i class="bi bi-bookmark-plus"></i> Request</button>
                                    <small class="d-block text-center mt-1"><?php echo (int)$b['available_copies']; ?> of <?php echo (int)$b['total_copies']; ?> free</small>
                                </form>
                            <?php else: ?>
                                <div class="lb-act"><span class="sp-pill">Not available now</span></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
sp_footer();
