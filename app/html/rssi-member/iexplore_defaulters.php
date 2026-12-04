<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include __DIR__ . "/defaulters_query.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$associateId = (isset($_GET['associateId']) && $_GET['associateId'] !== '') ? $_GET['associateId'] : null;

$result = pg_query_params($con, getDefaulterQuery(), [$associateId]);
$rows = $result ? pg_fetch_all($result) : [];
$rows = $rows ?: [];

// Dropdown list: one entry per associate, with course count
$defaulters = [];
foreach ($rows as $r) {
    $id = $r['associatenumber'];
    if (!isset($defaulters[$id])) {
        $defaulters[$id] = ['name' => $r['fullname'], 'count' => 0];
    }
    $defaulters[$id]['count']++;
}
?>

<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>

    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <style>
        .modal {
            background-color: rgba(0, 0, 0, 0.4);
        }

        #previewFrame {
            width: 100%;
            height: 420px;
            border: 1px solid #dee2e6;
        }

        #waPreview {
            white-space: pre-wrap;
            background: #dcf8c6;
            padding: 12px;
            border-radius: 8px;
            max-height: 420px;
            overflow: auto;
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <br>
                            <div class="row align-items-end g-2">
                                <div class="col-md-5">
                                    <label for="notifyUser" class="form-label">Notify defaulter</label>
                                    <select id="notifyUser" class="form-select">
                                        <option value="" selected disabled hidden>Select associate</option>
                                        <?php foreach ($defaulters as $id => $d) { ?>
                                            <option value="<?= htmlspecialchars($id) ?>">
                                                <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($id) ?>) - <?= (int)$d['count'] ?> course(s)
                                            </option>
                                        <?php } ?>
                                    </select>
                                </div>
                                <div class="col-md-auto">
                                    <button type="button" class="btn btn-primary btn-sm" id="btnEmail">
                                        <i class="bi bi-envelope"></i> Email
                                    </button>
                                    <button type="button" class="btn btn-success btn-sm" id="btnWhatsApp">
                                        <i class="bi bi-whatsapp"></i> WhatsApp
                                    </button>
                                </div>
                                <div class="col text-end">
                                    <a href="my_learning.php">iExplore Learning</a>
                                </div>
                            </div>

                            <div class="container my-4">
                                <div id="notifyAlert"></div>
                                <div class="table-responsive">
                                    <table id="coursesTable" class="table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Associate Number</th>
                                                <th scope="col">Full Name</th>
                                                <th scope="col">Course Id</th>
                                                <th scope="col">Course Name</th>
                                                <th scope="col">Status</th>
                                                <th scope="col">Expired On</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($rows as $row) { ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($row['associatenumber']) ?></td>
                                                    <td><?= htmlspecialchars($row['fullname']) ?></td>
                                                    <td><?= htmlspecialchars($row['courseid']) ?></td>
                                                    <td><?= htmlspecialchars($row['coursename']) ?></td>
                                                    <td><?= htmlspecialchars($row['status']) ?></td>
                                                    <td><?= htmlspecialchars($row['expired_on'] ?? '') ?></td>
                                                </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Preview Modal -->
    <div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="previewTitle">Preview</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="previewWarning" class="alert alert-warning d-none"></div>
                    <div id="previewMeta" class="mb-3 small"></div>
                    <iframe id="previewFrame" sandbox="" class="d-none"></iframe>
                    <div id="waPreview" class="d-none"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm" id="confirmSend">Send</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            $('#coursesTable').DataTable({
                "order": []
            });

            const modal = new bootstrap.Modal(document.getElementById('previewModal'));
            let current = {
                id: null,
                channel: null,
                link: null
            };

            const esc = s => $('<div>').text(s || '-').html();

            function showAlert(cls, text) {
                $('#notifyAlert').html('<div class="alert alert-' + cls + ' alert-dismissible fade show">' + esc(text) +
                    '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>');
            }

            function openPreview(channel) {
                const id = $('#notifyUser').val();
                if (!id) {
                    alert('Please select an associate first.');
                    return;
                }

                const btn = channel === 'email' ? $('#btnEmail') : $('#btnWhatsApp');
                const original = btn.html();
                btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');

                $.post('notify_defaulters.php', {
                        action: 'preview',
                        associateId: id,
                        channel: channel
                    }, null, 'json')
                    .done(function(res) {
                        if (!res.success) {
                            alert(res.message || 'Could not load preview.');
                            return;
                        }

                        current = {
                            id: id,
                            channel: channel,
                            link: res.link || null
                        };
                        $('#previewTitle').text(channel === 'email' ? 'Email preview' : 'WhatsApp preview');

                        if (res.warning) $('#previewWarning').text(res.warning).removeClass('d-none');
                        else $('#previewWarning').addClass('d-none');

                        if (channel === 'email') {
                            $('#previewMeta').html(
                                '<div><strong>To:</strong> ' + esc(res.to) + '</div>' +
                                '<div><strong>CC (supervisor):</strong> ' + esc(res.cc) + '</div>' +
                                '<div><strong>Subject:</strong> ' + esc(res.subject) + '</div>');
                            $('#waPreview').addClass('d-none');
                            $('#previewFrame').removeClass('d-none').attr('srcdoc', res.html);
                            $('#confirmSend').removeClass('btn-success').addClass('btn-primary')
                                .html('<i class="bi bi-envelope"></i> Send Email');
                        } else {
                            $('#previewMeta').html('<div><strong>To:</strong> ' + esc(res.to) + '</div>');
                            $('#previewFrame').addClass('d-none').attr('srcdoc', '');
                            $('#waPreview').removeClass('d-none').text(res.text);
                            $('#confirmSend').removeClass('btn-primary').addClass('btn-success')
                                .html('<i class="bi bi-whatsapp"></i> Open WhatsApp');
                        }

                        $('#confirmSend').prop('disabled', !res.can_send);
                        modal.show();
                    })
                    .fail(function() {
                        alert('Request failed. Please try again.');
                    })
                    .always(function() {
                        btn.prop('disabled', false).html(original);
                    });
            }

            $('#btnEmail').on('click', function() {
                openPreview('email');
            });
            $('#btnWhatsApp').on('click', function() {
                openPreview('whatsapp');
            });

            $('#confirmSend').on('click', function() {
                // WhatsApp: just open the wa.me link, no server call
                if (current.channel === 'whatsapp') {
                    if (current.link) window.open(current.link, '_blank', 'noopener');
                    modal.hide();
                    return;
                }

                // Email: send via server
                const btn = $(this);
                const original = btn.html();
                btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Sending...');

                $.post('notify_defaulters.php', {
                        action: 'send',
                        associateId: current.id,
                        channel: 'email'
                    }, null, 'json')
                    .done(function(res) {
                        modal.hide();
                        showAlert(res.success ? 'success' : 'danger', res.message || (res.success ? 'Sent.' : 'Failed.'));
                    })
                    .fail(function(xhr) {
                        let msg = 'Request failed.';
                        try {
                            msg = JSON.parse(xhr.responseText).message || msg;
                        } catch (e) {}
                        modal.hide();
                        showAlert('danger', msg);
                    })
                    .always(function() {
                        btn.prop('disabled', false).html(original);
                    });
            });
        });
    </script>
</body>

</html>