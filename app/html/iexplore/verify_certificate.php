<?php

/**
 * Public Certificate Verification Page (QR-code landing page)
 *
 * Usage:  verify_certificate.php?id=RSSI-0012-0045
 *
 * - No login required (public page).
 * - Shows only minimal, non-sensitive data (no email, contact, session ID or OTP).
 */
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/certificate_config.php";

header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

function vc_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$prefix   = (string)$certConfig['certificate_prefix'];
$rawId    = trim((string)($_GET['id'] ?? ($_GET['cert_id'] ?? '')));
$state    = 'empty';      // empty | invalid_format | not_found | not_valid | verified
$cert     = null;

if ($rawId !== '') {
    $prefixEsc = preg_quote($prefix, '/');

    if (!preg_match('/^(?:' . $prefixEsc . '-)?(\d{1,9})-(\d{1,9})$/i', $rawId, $m)) {
        $state = 'invalid_format';
    } else {
        $examId    = (int)$m[1];
        $attemptId = (int)$m[2];

        $sql = "
            SELECT
                uexam.id AS attempt_id,
                uexam.score,
                uexam.created_at AS attempt_date,
                s.status AS session_status,
                e.id AS exam_id,
                e.name AS exam_name,
                e.total_questions,
                e.mastery_score,
                e.is_certification_course,
                u.name AS candidate_name,
                u.email AS candidate_email
            FROM test_user_exams uexam
            JOIN test_exams e ON uexam.exam_id = e.id
            JOIN test_user_sessions s ON s.user_exam_id = uexam.id
            LEFT JOIN test_users u ON uexam.user_id = u.id
            WHERE e.id = $1 AND uexam.id = $2
            LIMIT 1
        ";
        $res = isset($con) ? pg_query_params($con, $sql, [$examId, $attemptId]) : false;
        $row = $res ? pg_fetch_assoc($res) : false;

        if (!$row) {
            $state = 'not_found';
        } else {
            $eligible = certIsEligible(
                $row['session_status'],
                $row['is_certification_course'],
                $row['mastery_score'],
                $row['score'],
                $row['total_questions']
            );

            if (!$eligible) {
                $state = 'not_valid';
            } else {
                $pct = certCalculatePercentage($row['score'], $row['total_questions']);
                $candidateName = !empty($row['candidate_name'])
                    ? $row['candidate_name']
                    : explode('@', (string)($row['candidate_email'] ?: 'Candidate'))[0];

                $cert = [
                    'cert_no'   => sprintf('%s-%04d-%04d', $prefix, (int)$row['exam_id'], (int)$row['attempt_id']),
                    'candidate' => $candidateName,
                    'exam'      => $row['exam_name'],
                    'score'     => $row['score'] . ' / ' . (int)$row['total_questions'],
                    'percent'   => certFormatPercent($pct),
                    'mastery'   => certFormatPercent((float)$row['mastery_score']),
                    'issued'    => !empty($row['attempt_date']) ? date('d F Y', strtotime($row['attempt_date'])) : '-',
                    'issuer'    => $certConfig['issuer_name'],
                ];
                $state = 'verified';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Certificate Verification<?= !empty($certConfig['issuer_name']) ? ' | ' . vc_h($certConfig['issuer_name']) : '' ?></title>
    <link href="../img/favicon.ico" rel="icon">
    <style>
        :root {
            --bg: #f3f5f9;
            --card: #ffffff;
            --text: #1f2937;
            --muted: #6b7280;
            --border: #e5e7eb;
            --ok: #15803d;
            --ok-bg: #dcfce7;
            --bad: #b91c1c;
            --bad-bg: #fee2e2;
            --warn: #b45309;
            --warn-bg: #fef3c7;
            --brand: #0d6efd;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            line-height: 1.45;
            -webkit-text-size-adjust: 100%;
        }

        .wrap {
            max-width: 520px;
            margin: 0 auto;
            padding: 16px;
        }

        .brand {
            text-align: center;
            padding: 12px 0 4px;
        }

        .brand img {
            max-height: 56px;
            max-width: 70%;
        }

        .brand h1 {
            font-size: 1.05rem;
            margin: 8px 0 0;
            color: var(--muted);
            font-weight: 600;
            letter-spacing: .02em;
        }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 14px;
            overflow: hidden;
            margin-top: 14px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, .06);
        }

        .banner {
            padding: 20px 16px;
            text-align: center;
        }

        .banner .icon {
            font-size: 2.6rem;
            line-height: 1;
        }

        .banner h2 {
            margin: 8px 0 2px;
            font-size: 1.3rem;
        }

        .banner p {
            margin: 0;
            font-size: .92rem;
        }

        .banner.ok {
            background: var(--ok-bg);
            color: var(--ok);
        }

        .banner.bad {
            background: var(--bad-bg);
            color: var(--bad);
        }

        .banner.warn {
            background: var(--warn-bg);
            color: var(--warn);
        }

        dl {
            margin: 0;
            padding: 6px 16px 10px;
        }

        .row {
            padding: 11px 0;
            border-bottom: 1px solid var(--border);
        }

        .row:last-child {
            border-bottom: 0;
        }

        dt {
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: var(--muted);
            margin: 0 0 2px;
        }

        dd {
            margin: 0;
            font-size: 1.02rem;
            font-weight: 600;
            word-break: break-word;
        }

        dd.mono {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            color: var(--ok);
        }

        .grid2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }

        form {
            padding: 16px;
        }

        label {
            display: block;
            font-size: .85rem;
            color: var(--muted);
            margin-bottom: 6px;
        }

        input[type=text] {
            width: 100%;
            font-size: 1rem;
            padding: 12px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            outline: none;
        }

        input[type=text]:focus {
            border-color: var(--brand);
            box-shadow: 0 0 0 3px rgba(13, 110, 253, .15);
        }

        button {
            width: 100%;
            margin-top: 10px;
            padding: 12px;
            font-size: 1rem;
            font-weight: 600;
            color: #fff;
            background: var(--brand);
            border: 0;
            border-radius: 10px;
            cursor: pointer;
        }

        .foot {
            text-align: center;
            font-size: .78rem;
            color: var(--muted);
            margin: 16px 0 24px;
        }

        /* Tabs */
        .tabs {
            display: flex;
            border-bottom: 1px solid var(--border);
        }

        .tab {
            flex: 1;
            padding: 12px;
            text-align: center;
            font-size: .9rem;
            font-weight: 600;
            color: var(--muted);
            background: #f8fafc;
            border: 0;
            cursor: pointer;
            transition: background .15s, color .15s;
        }

        .tab:first-child {
            border-top-left-radius: 14px;
        }

        .tab:last-child {
            border-top-right-radius: 14px;
        }

        .tab.active {
            background: var(--card);
            color: var(--brand);
            border-bottom: 2px solid var(--brand);
        }

        /* Scanner panel */
        .scanner {
            padding: 16px;
            display: none;
        }

        .scanner.active {
            display: block;
        }

        #qr-reader {
            width: 100%;
            border-radius: 10px;
            overflow: hidden;
            background: #000;
            aspect-ratio: 1 / 1;
            position: relative;
        }

        #qr-reader video {
            width: 100% !important;
            height: 100% !important;
            object-fit: cover;
        }

        #qr-reader .scan-frame {
            position: absolute;
            inset: 12%;
            border: 2px solid #fff;
            border-radius: 12px;
            box-shadow: 0 0 0 9999px rgba(0, 0, 0, .35);
            pointer-events: none;
        }

        .scan-status {
            text-align: center;
            font-size: .85rem;
            color: var(--muted);
            margin-top: 10px;
            min-height: 1.2em;
        }

        .scan-status.error {
            color: var(--bad);
        }

        .btn-secondary {
            width: 100%;
            margin-top: 10px;
            padding: 10px;
            font-size: .9rem;
            font-weight: 600;
            color: var(--brand);
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 10px;
            cursor: pointer;
        }

        .btn-secondary:disabled {
            opacity: .5;
            cursor: not-allowed;
        }
    </style>
</head>

<body>
    <div class="wrap">
        <div class="brand">
            <?php if (!empty($certConfig['logo_path'])): ?>
                <img src="<?= vc_h($certConfig['logo_path']) ?>" alt="<?= vc_h($certConfig['issuer_name'] ?? '') ?>" onerror="this.style.display='none'">
            <?php endif; ?>
            <h1>Certificate Verification</h1>
        </div>

        <?php if ($state === 'verified'): ?>
            <div class="card">
                <div class="banner ok">
                    <div class="icon">&#10004;</div>
                    <h2>Verified &ndash; Valid Certificate</h2>
                    <p>This certificate was issued by <?= vc_h($cert['issuer']) ?>.</p>
                </div>
                <dl>
                    <div class="row">
                        <dt>Certificate ID</dt>
                        <dd class="mono"><?= vc_h($cert['cert_no']) ?></dd>
                    </div>
                    <div class="row">
                        <dt>Awarded To</dt>
                        <dd><?= vc_h($cert['candidate']) ?></dd>
                    </div>
                    <div class="row">
                        <dt>Exam / Course</dt>
                        <dd><?= vc_h($cert['exam']) ?></dd>
                    </div>
                    <div class="row grid2">
                        <div>
                            <dt>Score</dt>
                            <dd><?= vc_h($cert['score']) ?></dd>
                        </div>
                        <div>
                            <dt>Percentage</dt>
                            <dd><?= vc_h($cert['percent']) ?></dd>
                        </div>
                    </div>
                    <div class="row grid2">
                        <div>
                            <dt>Required (Mastery)</dt>
                            <dd><?= vc_h($cert['mastery']) ?></dd>
                        </div>
                        <div>
                            <dt>Date of Issue</dt>
                            <dd><?= vc_h($cert['issued']) ?></dd>
                        </div>
                    </div>
                    <div class="row">
                        <dt>Issued By</dt>
                        <dd><?= vc_h($cert['issuer']) ?></dd>
                    </div>
                </dl>
            </div>

        <?php elseif ($state === 'not_valid'): ?>
            <div class="card">
                <div class="banner warn">
                    <div class="icon">&#9888;</div>
                    <h2>Not a Valid Certificate</h2>
                    <p>A record exists for this ID, but no certificate was issued against it.</p>
                </div>
            </div>

        <?php elseif ($state === 'not_found'): ?>
            <div class="card">
                <div class="banner bad">
                    <div class="icon">&#10006;</div>
                    <h2>Certificate Not Found</h2>
                    <p>No certificate matches <strong><?= vc_h($rawId) ?></strong>. Please check the ID and try again.</p>
                </div>
            </div>

        <?php elseif ($state === 'invalid_format'): ?>
            <div class="card">
                <div class="banner bad">
                    <div class="icon">&#10006;</div>
                    <h2>Invalid Certificate ID</h2>
                    <p>The ID should look like <strong><?= vc_h($prefix) ?>-0012-0045</strong>.</p>
                </div>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="tabs" role="tablist">
                <button type="button" class="tab active" id="tab-manual" role="tab"
                    aria-selected="true" aria-controls="panel-manual">Enter ID</button>
                <button type="button" class="tab" id="tab-scan" role="tab"
                    aria-selected="false" aria-controls="panel-scan">Scan QR</button>
            </div>

            <!-- Manual entry panel -->
            <div id="panel-manual" role="tabpanel" aria-labelledby="tab-manual">
                <form method="GET" autocomplete="off">
                    <label for="id"><?= $state === 'empty' ? 'Enter the Certificate ID printed on the certificate' : 'Verify another certificate' ?></label>
                    <input type="text" id="id" name="id" inputmode="text" autocapitalize="characters"
                        placeholder="<?= vc_h($prefix) ?>-0001-0001"
                        value="<?= $state === 'empty' ? '' : vc_h($rawId) ?>" required>
                    <button type="submit">Verify Certificate</button>
                </form>
            </div>

            <!-- Scanner panel -->
            <div id="panel-scan" class="scanner" role="tabpanel" aria-labelledby="tab-scan">
                <div id="qr-reader">
                    <div class="scan-frame"></div>
                </div>
                <div class="scan-status" id="scan-status">Point the camera at the certificate QR code.</div>
                <button type="button" class="btn-secondary" id="scan-start">Start Camera</button>
                <button type="button" class="btn-secondary" id="scan-stop" style="display:none;">Stop Camera</button>
            </div>
        </div>

        <div class="foot">
            Checked on <?= vc_h(date('d M Y, h:i A')) ?><br>
            <?= vc_h($certConfig['issuer_name'] ?? '') ?>
        </div>
    </div>
    <script>
        (function() {
            'use strict';

            var tabManual = document.getElementById('tab-manual');
            var tabScan = document.getElementById('tab-scan');
            var panelManual = document.getElementById('panel-manual');
            var panelScan = document.getElementById('panel-scan');
            var qrReader = document.getElementById('qr-reader');
            var statusEl = document.getElementById('scan-status');
            var startBtn = document.getElementById('scan-start');
            var stopBtn = document.getElementById('scan-stop');
            var idInput = document.getElementById('id');

            var stream = null;
            var rafId = null;
            var detector = null;
            var scanning = false;

            function setStatus(msg, isError) {
                statusEl.textContent = msg;
                statusEl.classList.toggle('error', !!isError);
            }

            function stopScan() {
                scanning = false;
                if (rafId) {
                    cancelAnimationFrame(rafId);
                    rafId = null;
                }
                if (stream) {
                    stream.getTracks().forEach(function(t) {
                        t.stop();
                    });
                    stream = null;
                }
                // Remove any video element we added
                var v = qrReader.querySelector('video');
                if (v) v.remove();
                startBtn.style.display = '';
                stopBtn.style.display = 'none';
                setStatus('Camera stopped.');
            }

            function showTab(which) {
                var isScan = which === 'scan';
                tabManual.classList.toggle('active', !isScan);
                tabScan.classList.toggle('active', isScan);
                tabManual.setAttribute('aria-selected', String(!isScan));
                tabScan.setAttribute('aria-selected', String(isScan));
                panelManual.style.display = isScan ? 'none' : '';
                panelScan.classList.toggle('active', isScan);
                if (!isScan) stopScan();
            }

            tabManual.addEventListener('click', function() {
                showTab('manual');
            });
            tabScan.addEventListener('click', function() {
                showTab('scan');
            });

            // Extract a certificate ID from arbitrary QR text.
            // Accepts: "RSSI-0012-0045", "0012-0045", or a full URL with ?id=...
            function extractCertId(text) {
                if (!text) return null;
                var m = text.match(/(?:[?&]id=)([A-Za-z0-9\-]+)/i);
                if (m) return m[1];
                m = text.match(/\b(?:[A-Z]{2,10}-)?\d{1,9}-\d{1,9}\b/i);
                if (m) return m[0];
                return null;
            }

            function handleDecoded(text) {
                var certId = extractCertId(text);
                if (!certId) {
                    setStatus('QR code detected, but it is not a certificate ID.', true);
                    return;
                }
                setStatus('Certificate ID found: ' + certId + '. Verifying…');
                // Stop camera, fill the manual field, and submit the form.
                stopScan();
                idInput.value = certId;
                // Small delay so the user sees the message
                setTimeout(function() {
                    idInput.form.submit();
                }, 300);
            }

            // Preferred path: native BarcodeDetector
            async function startWithBarcodeDetector() {
                detector = new BarcodeDetector({
                    formats: ['qr_code']
                });
                stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: 'environment'
                    },
                    audio: false
                });
                var video = document.createElement('video');
                video.setAttribute('playsinline', '');
                video.muted = true;
                video.autoplay = true;
                qrReader.insertBefore(video, qrReader.firstChild);
                video.srcObject = stream;
                await video.play();

                scanning = true;
                startBtn.style.display = 'none';
                stopBtn.style.display = '';
                setStatus('Scanning…');

                var tick = async function() {
                    if (!scanning) return;
                    try {
                        var codes = await detector.detect(video);
                        if (codes && codes.length) {
                            handleDecoded(codes[0].rawValue || '');
                            return;
                        }
                    } catch (e) {
                        /* ignore transient errors */
                    }
                    rafId = requestAnimationFrame(tick);
                };
                rafId = requestAnimationFrame(tick);
            }

            // Fallback: getUserMedia + manual canvas decode is not reliable,
            // so load html5-qrcode for browsers without BarcodeDetector.
            function loadScript(src) {
                return new Promise(function(resolve, reject) {
                    var s = document.createElement('script');
                    s.src = src;
                    s.onload = resolve;
                    s.onerror = reject;
                    document.head.appendChild(s);
                });
            }

            async function startWithFallback() {
                if (!window.Html5Qrcode) {
                    setStatus('Loading scanner…');
                    await loadScript('https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js');
                }
                startBtn.style.display = 'none';
                stopBtn.style.display = '';
                var html5 = new Html5Qrcode('qr-reader');
                window.__html5 = html5;
                await html5.start({
                        facingMode: 'environment'
                    }, {
                        fps: 10,
                        qrbox: 250
                    },
                    function(decodedText) {
                        handleDecoded(decodedText);
                    },
                    function() {
                        /* per-frame errors are noisy; ignore */
                    }
                );
                setStatus('Scanning…');
            }

            startBtn.addEventListener('click', async function() {
                try {
                    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                        setStatus('Camera is not available in this browser.', true);
                        return;
                    }
                    if ('BarcodeDetector' in window) {
                        await startWithBarcodeDetector();
                    } else {
                        await startWithFallback();
                    }
                } catch (err) {
                    setStatus('Could not start camera: ' + (err && err.message ? err.message : 'unknown error'), true);
                    stopScan();
                }
            });

            stopBtn.addEventListener('click', function() {
                if (window.__html5) {
                    window.__html5.stop().then(function() {
                        window.__html5.clear();
                        window.__html5 = null;
                        startBtn.style.display = '';
                        stopBtn.style.display = 'none';
                        setStatus('Camera stopped.');
                    }).catch(function() {});
                } else {
                    stopScan();
                }
            });

            // Clean up when leaving the page
            window.addEventListener('pagehide', function() {
                if (window.__html5) {
                    try {
                        window.__html5.stop();
                    } catch (e) {}
                }
                if (stream) {
                    stream.getTracks().forEach(function(t) {
                        t.stop();
                    });
                }
            });
        })();
    </script>
</body>

</html>