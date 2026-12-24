<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/student_attrition_data.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$f = sa_filters($_GET);
$data = sa_data($con, $f);
$rows = $data['students'];
$money = fn($n) => '₹' . number_format((float)$n, 0);
$day = fn($v) => $v ? date('d M Y', strtotime($v)) : '';

// Quick ranges
$ayStart = (int)date('Y') - ((int)date('n') < 4 ? 1 : 0);
$presets = [
    'This month' => [date('Y-m-01'), date('Y-m-d')],
    'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'This academic year' => ["$ayStart-04-01", date('Y-m-d')],
    'Last academic year' => [($ayStart - 1) . '-04-01', "$ayStart-03-31"],
];
$keep = array_filter(['class' => $f['class'], 'category' => $f['category'], 'student_id' => $f['student_id']]);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .sa-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 14px 18px; margin-bottom: 14px; }
        .sa-filters { display: grid; grid-template-columns: 150px 150px repeat(3, minmax(0, 1fr)) auto; gap: 10px; align-items: start; }
        @media (max-width: 1199px) { .sa-filters { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .sa-filters .form-label { font-size: .76rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
        .sa-presets { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 10px; align-items: center; }
        .sa-presets a { font-size: .8rem; padding: 3px 10px; border-radius: 99px; border: 1px solid var(--rm-line); color: #475569; text-decoration: none; background: #fff; }
        .sa-presets a.on, .sa-presets a:hover { background: var(--rm-brand-soft); border-color: #cfdcf8; color: var(--rm-brand); }
        .select2-container--default .select2-selection--multiple { border: 1px solid #dee2e6; border-radius: 8px; min-height: 31px; padding: 0 4px 2px; }
        .select2-container--default.select2-container--focus .select2-selection--multiple { border-color: #9fb8ef; }
        .select2-container--default .select2-selection--multiple .select2-selection__choice { background: var(--rm-brand-soft); border: 0; color: #1d4ab0; border-radius: 6px; font-size: .8rem; margin-top: 4px; }
        .select2-container .select2-search--inline .select2-search__field { margin-top: 5px; font-size: .85rem; }
        .sa-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
        .sa-t { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .sa-t th { color: var(--rm-sub); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; cursor: pointer; user-select: none; }
        .sa-t th.nosort { cursor: default; }
        .sa-t td { padding: 10px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .sa-t tr:last-child td { border-bottom: 0; }
        .sa-t .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .sa-due { font-weight: 650; color: var(--rm-bad); }
        .sa-rem { max-width: 260px; color: #374151; }
        .sa-rem.clip { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .sa-more { font-size: .76rem; border: 0; background: none; padding: 0; color: var(--rm-brand); }
        .sa-bars { display: flex; height: 6px; border-radius: 99px; overflow: hidden; background: #eef1f5; margin-top: 8px; }
        .sa-bars i { display: block; height: 100%; }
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
            <form method="GET" id="filterForm" class="sa-card">
                <div class="sa-filters">
                    <div><label class="form-label" for="start_date">From</label><input type="date" class="form-control form-control-sm" name="start_date" id="start_date" value="<?= $h($f['start_date']) ?>"></div>
                    <div><label class="form-label" for="end_date">To</label><input type="date" class="form-control form-control-sm" name="end_date" id="end_date" value="<?= $h($f['end_date']) ?>"></div>
                    <div><label class="form-label" for="classes">Class</label><select class="form-select" id="classes" name="class[]" multiple><?php foreach ($f['class'] as $v): ?><option value="<?= $h($v) ?>" selected><?= $h($v) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="categories">Category</label><select class="form-select" id="categories" name="category[]" multiple><?php foreach ($f['category'] as $v): ?><option value="<?= $h($v) ?>" selected><?= $h($v) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="student_ids">Student (inactive)</label><select class="form-select" id="student_ids" name="student_id[]" multiple><?php foreach ($f['student_id'] as $v): ?><option value="<?= $h($v) ?>" selected><?= $h($v) ?></option><?php endforeach; ?></select></div>
                    <div class="d-flex gap-2"><button class="btn btn-primary btn-sm"><i class="bi bi-funnel"></i> Apply</button><a href="student_attrition.php" class="btn btn-light btn-sm">Reset</a></div>
                </div>
                <div class="sa-presets">
                    <?php foreach ($presets as $label => [$a, $b]): ?>
                        <a href="?<?= $h(http_build_query($keep + ['start_date' => $a, 'end_date' => $b])) ?>" class="<?= !$f['student_id_only'] && $f['start_date'] === $a && $f['end_date'] === $b ? 'on' : '' ?>"><?= $label ?></a>
                    <?php endforeach; ?>
                    <label class="form-check-label small ms-auto d-flex align-items-center gap-1"><input class="form-check-input mt-0" type="checkbox" name="student_id_only" value="1" <?= $f['student_id_only'] ? 'checked' : '' ?>> Only the chosen students (ignore dates and other filters)</label>
                </div>
            </form>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-people"></i><div class="k">Enrolled in period</div><div class="v"><?= number_format($data['total']) ?></div><div class="n"><?= $f['student_id_only'] ? 'Chosen students' : number_format($data['new']) . ' new admission' . ($data['new'] == 1 ? '' : 's') ?></div></div>
                <div class="rm-stat"><i class="bi bi-person-check"></i><div class="k">Active</div><div class="v"><?= number_format($data['at_start']) ?> → <?= number_format($data['at_end']) ?></div><div class="n">At the start → at the end · retention <?= $data['retention'] ?>%</div></div>
                <div class="rm-stat <?= $data['left'] ? 'hl' : '' ?>"><i class="bi bi-person-dash"></i><div class="k">Left</div><div class="v"><?= number_format($data['left']) ?> <span class="fs-6 fw-semibold text-muted"><?= $data['attrition'] ?>%</span></div>
                    <?php $g = $data['gender']; $gt = max(1, array_sum($g)); ?>
                    <div class="n">Male <?= $g['Male'] ?> · Female <?= $g['Female'] ?><?= $g['Binary'] ? ' · Binary ' . $g['Binary'] : '' ?></div>
                    <div class="sa-bars" title="Leavers by gender"><i style="width:<?= $g['Male'] / $gt * 100 ?>%;background:#93b4f0"></i><i style="width:<?= $g['Female'] / $gt * 100 ?>%;background:#f2a7bf"></i><i style="width:<?= $g['Binary'] / $gt * 100 ?>%;background:#c4b5fd"></i></div>
                </div>
                <div class="rm-stat"><i class="bi bi-cash-coin"></i><div class="k">Fees left unpaid</div><div class="v"><?= $money($data['total_due']) ?></div><div class="n"><?= $data['with_due'] ?> of <?= count($rows) ?> leaver<?= count($rows) === 1 ? '' : 's' ?> owe fees</div></div>
            </div>

            <div class="sa-card">
                <div class="sa-bar">
                    <b>Students who left</b><span class="rm-meta"><?= count($rows) ?> · <?= $f['student_id_only'] ? 'chosen students' : $h($day($f['start_date'])) . ' – ' . $h($day($f['end_date'])) ?></span>
                    <input type="search" id="q" class="form-control form-control-sm ms-auto" style="width:220px" placeholder="Search name, ID, class…">
                    <label class="form-check-label small d-flex align-items-center gap-1"><input class="form-check-input mt-0" type="checkbox" id="dueOnly"> Only with dues</label>
                    <a href="export_student_attrition.php?<?= $h(http_build_query($_GET)) ?>" class="btn btn-light btn-sm"><i class="bi bi-download"></i> Export CSV</a>
                </div>
                <?php if (!$rows): ?>
                    <div class="rm-empty"><i class="bi bi-emoji-smile"></i>No student left in this period.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="sa-t" id="saTable">
                            <thead><tr><th data-k="name">Student</th><th data-k="doa">Joined</th><th data-k="left">Left on</th><th data-k="last">Last attended</th><th data-k="dur">Time with us</th><th data-k="due" class="num">Due at exit</th><th class="nosort">Remarks</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $s):
                                    $rem = trim((string)$s['remarks']); ?>
                                    <tr data-name="<?= $h(mb_strtolower($s['studentname'])) ?>" data-doa="<?= $h($s['doa']) ?>" data-left="<?= $h($s['effectivefrom']) ?>" data-last="<?= $h($s['last_attended_date']) ?>" data-dur="<?= (int)$s['total_duration_days'] ?>" data-due="<?= $s['due_amount'] ?>">
                                        <td><div class="fw-semibold"><?= $h($s['studentname']) ?></div><div class="rm-meta"><?= $h($s['student_id']) ?> · Class <?= $h($s['class']) ?><?= $s['category'] ? ' · ' . $h($s['category']) : '' ?></div></td>
                                        <td style="white-space:nowrap"><?= $h($day($s['doa'])) ?: '<span class="rm-meta">—</span>' ?></td>
                                        <td style="white-space:nowrap"><?= $h($day($s['effectivefrom'])) ?: '<span class="rm-meta">—</span>' ?></td>
                                        <td style="white-space:nowrap"><?= $s['last_attended_date'] ? $h($day($s['last_attended_date'])) : '<span class="rm-meta">Never</span>' ?></td>
                                        <td style="white-space:nowrap"><?= $h($s['class_attended']) ?: '<span class="rm-meta">—</span>' ?></td>
                                        <td class="num">
                                            <?php if ($s['due_amount'] > 0): ?><span class="sa-due"><?= $money($s['due_amount']) ?></span><?php elseif ($s['due_amount'] < 0): ?><span class="text-success"><?= $money(-$s['due_amount']) ?> extra</span><?php else: ?><span class="rm-meta"><?= $s['no_plan'] ? 'No fee plan' : 'Nil' ?></span><?php endif; ?>
                                            <div class="rm-meta">up to <?= $h($s['fees_due_upto']) ?></div>
                                        </td>
                                        <td><?php if ($rem !== ''): ?><div class="sa-rem <?= mb_strlen($rem) > 80 ? 'clip' : '' ?>"><?= $h($rem) ?></div><?php if (mb_strlen($rem) > 80): ?><button type="button" class="sa-more">Show more</button><?php endif; ?><?php else: ?><span class="rm-meta">—</span><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="rm-empty" id="noneHere" hidden><i class="bi bi-search"></i>No student matches.</div>
                    <div class="rm-meta mt-2">Due at exit uses the same fee rules as Fee collection: fees up to the month of the last attendance, minus concessions and payments, plus earlier unpaid months.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script>
        $(function () {
            const s2 = (sel, url, ph) => $(sel).select2({
                ajax: { url, dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results }), cache: true },
                placeholder: ph, width: '100%', minimumInputLength: 2, multiple: true
            });
            s2('#student_ids', 'fetch_students.php?isInactive=true', 'Name or ID');
            s2('#categories', 'fetch_category.php', 'Any category');
            s2('#classes', 'fetch_class.php', 'Any class');
        });

        (function () {
            const rows = [...document.querySelectorAll('#saTable tbody tr')];
            const q = document.getElementById('q'), dueOnly = document.getElementById('dueOnly');
            function filter() {
                const t = q.value.toLowerCase().trim(); let shown = 0;
                rows.forEach(r => { const ok = (!t || r.textContent.toLowerCase().includes(t)) && (!dueOnly.checked || +r.dataset.due > 0); r.hidden = !ok; if (ok) shown++; });
                const n = document.getElementById('noneHere'); if (n) n.hidden = shown > 0 || !rows.length;
            }
            q && q.addEventListener('input', filter);
            dueOnly && dueOnly.addEventListener('change', filter);
            let dir = {};
            document.querySelectorAll('#saTable th[data-k]').forEach(th => th.addEventListener('click', () => {
                const k = th.dataset.k; dir[k] = -(dir[k] || -1);
                const num = k === 'dur' || k === 'due';
                rows.sort((a, b) => { const x = a.dataset[k] || '', y = b.dataset[k] || ''; return (num ? (+x - +y) : x.localeCompare(y)) * dir[k]; });
                const tb = document.querySelector('#saTable tbody'); rows.forEach(r => tb.appendChild(r));
            }));
            document.querySelectorAll('.sa-more').forEach(b => b.addEventListener('click', () => { const o = b.previousElementSibling.classList.toggle('clip'); b.textContent = o ? 'Show more' : 'Show less'; }));
        })();
    </script>
</body>

</html>
