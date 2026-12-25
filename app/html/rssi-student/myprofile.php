<?php
require_once __DIR__ . '/includes/sp_core.php';
sp_start('profile');
$s = $SP['student'];
$ctx = $SP['ctx'];
$can = sp_allowed_pages();
$v = fn($k) => trim((string)($s[$k] ?? ''));
$mask = fn($n) => strlen(preg_replace('/\D/', '', $n)) >= 8 ? 'XXXX XXXX ' . substr(preg_replace('/\D/', '', $n), -4) : $n;
$age = $v('dateofbirth') && strtotime($v('dateofbirth')) ? (int)date_diff(date_create($v('dateofbirth')), date_create('today'))->y : null;
$sections = [
    'About you' => [
        'Student ID' => $v('student_id'),
        'Name' => $v('studentname'),
        'Date of birth' => $v('dateofbirth') ? sp_date($v('dateofbirth')) . ($age !== null ? " ($age years)" : '') : '',
        'Gender' => $v('gender'),
        'Aadhaar number' => $v('studentaadhar') ? $mask($v('studentaadhar')) : '',
    ],
    'At RSSI' => [
        'Status' => $v('filterstatus'),
        'Class' => $ctx['class'],
        'Category' => $ctx['category'],
        'Branch' => $ctx['branch_name'],
        'Admission date' => sp_date($v('doa')),
        'Type of admission' => $v('type_of_admission'),
        'Medium' => $v('medium'),
        'Roll number' => $v('roll_number'),
    ],
    'School' => [
        'School' => $v('nameoftheschool'),
        'Board' => $v('nameoftheboard'),
        'Subjects' => $v('nameofthesubjects'),
    ],
    'Family and contact' => [
        'Guardian' => trim($v('guardiansname') . ($v('relationwithstudent') ? ' (' . $v('relationwithstudent') . ')' : '')),
        'Phone' => $v('contact'),
        'Alternate phone' => $v('alternate_number'),
        'Email' => $v('emailaddress'),
        'Emergency contact' => trim($v('emergency_contact_name') . ($v('emergency_contact_relation') ? ' (' . $v('emergency_contact_relation') . ')' : '') . ($v('emergency_contact_number') ? ', ' . $v('emergency_contact_number') : '')),
        'Address' => $v('postaladdress'),
        'Permanent address' => $v('permanentaddress') !== $v('postaladdress') ? $v('permanentaddress') : '',
    ],
];
$docs = array_filter([
    'Aadhaar card' => $v('upload_aadhar_card'),
    'Caste certificate' => $v('caste_document'),
    'Supporting document' => $v('supporting_doc'),
], fn($x) => $x !== '');

sp_header('My profile', 'profile');
?>
<style>
    .pf-dl { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px 24px; margin: 0; }
    .pf-dl dt { font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
    .pf-dl dd { margin: 2px 0 0; font-weight: 500; overflow-wrap: anywhere; }
</style>
<div class="card">
    <div class="card-body pt-4 d-flex gap-3 align-items-center flex-wrap">
        <?php echo sp_avatar($s, 72); ?>
        <div class="flex-grow-1">
            <h1 class="h4 fw-bold mb-1" style="color:#012970"><?php echo sp_e($s['studentname']); ?></h1>
            <div class="text-muted"><?php echo sp_e($s['student_id'] . ($ctx['class'] ? ' · ' . $ctx['class'] : '') . ($ctx['branch_name'] ? ' · ' . $ctx['branch_name'] : '')); ?></div>
        </div>
        <div class="d-flex gap-2 no-print">
            <?php if (isset($can['idcard'])): ?><a class="btn btn-outline-primary btn-sm" href="idcard.php"><i class="bi bi-person-vcard"></i> ID card</a><?php endif; ?>
            <button class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-8">
        <?php foreach ($sections as $title => $rows): $rows = array_filter($rows, fn($x) => trim((string)$x) !== ''); if (!$rows) continue; ?>
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title"><?php echo sp_e($title); ?></h5>
                    <dl class="pf-dl">
                        <?php foreach ($rows as $k => $val): ?><div><dt><?php echo sp_e($k); ?></dt><dd><?php echo sp_e($val); ?></dd></div><?php endforeach; ?>
                    </dl>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="col-lg-4">
        <div class="card" id="documents">
            <div class="card-body">
                <h5 class="card-title">My documents</h5>
                <ul class="sp-list">
                    <?php foreach ($docs as $name => $url): ?>
                        <li><span class="ic"><i class="bi bi-file-earmark-check"></i></span><div class="flex-grow-1"><div class="t"><?php echo sp_e($name); ?></div><small>Uploaded</small></div><a class="small fw-semibold" href="<?php echo sp_e($url); ?>" target="_blank" rel="noopener">Open</a></li>
                    <?php endforeach; ?>
                    <?php if (isset($can['idcard'])): ?><li><span class="ic"><i class="bi bi-person-vcard"></i></span><div class="flex-grow-1"><div class="t">Student ID card</div><small>Print or save as PDF</small></div><a class="small fw-semibold" href="idcard.php">Open</a></li><?php endif; ?>
                    <?php if (isset($can['certificates'])): ?><li><span class="ic"><i class="bi bi-award"></i></span><div class="flex-grow-1"><div class="t">Certificates</div><small>Awards and gems</small></div><a class="small fw-semibold" href="my_certificate.php">Open</a></li><?php endif; ?>
                    <?php if (!$docs && !isset($can['idcard']) && !isset($can['certificates'])): ?><li class="sp-empty">No documents uploaded.</li><?php endif; ?>
                </ul>
            </div>
        </div>
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Something wrong?</h5>
                <p class="small text-muted mb-2">If any detail here is wrong or has changed (phone number, address, school), please tell your centre in-charge so they can update it.</p>
                <?php echo sp_help(); ?>
            </div>
        </div>
    </div>
</div>
<?php
sp_footer();
