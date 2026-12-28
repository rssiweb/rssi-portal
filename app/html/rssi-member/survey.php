<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

/*
 * Family survey (door-to-door): one family per submission.
 *   survey_data            the family (respondent, centre, address, contacts, earning, needs)
 *   public_health_records  + appointments   when the family wants help with citizen services and books an appointment
 *   job_seeker_data        each family member who wants help finding a job (18–65)
 *   student_data           each child interested in admission
 * Everything is saved in one transaction. Values go to the database as query parameters (no manual escaping).
 */
$sv = fn($k) => trim((string) ($_POST[$k] ?? ''));
$nz = fn($v) => ($v === '' || $v === null) ? null : $v;
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));

function sv_back(bool $ok, string $msg): void
{
    $_SESSION['survey_flash'] = [$ok, $msg];
    header('Location: survey.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $parentName = $sv('parentName');
    $contact = preg_replace('/\D/', '', $sv('contact'));
    $locationId = $sv('location') !== '' ? (int) $sv('location') : null;
    if ($parentName === '' || !preg_match('/^\d{10}$/', $contact) || !$locationId) sv_back(false, 'Respondent name, centre and a 10-digit contact number are required.');
    $alt = preg_replace('/\D/', '', $sv('altcontact'));

    $interest = $sv('interestInAdmission') === 'yes' ? 'yes' : 'no';
    $needAssistance = $sv('needAssistance') === 'yes' ? 'yes' : 'no';
    $bookAppointment = ($needAssistance === 'yes' && $sv('bookAppointment') === 'yes') ? 'yes' : 'no';
    $needJob = $sv('needJobAssistance') === 'yes' ? 'yes' : 'no';
    $services = $needAssistance === 'yes' ? array_values(array_filter(array_map('trim', (array) ($_POST['servicesNeeded'] ?? [])), 'strlen')) : [];
    $otherService = $sv('otherService');
    if (in_array('Other', $services, true) && $otherService !== '') {
        $services = array_values(array_filter($services, fn($v) => $v !== 'Other'));
        $services[] = $otherService;
    }
    $familyId = uniqid();
    $now = date('Y-m-d H:i:s');

    pg_query($con, 'BEGIN');
    try {
        $r = pg_query_params($con, "INSERT INTO survey_data (parent_name, address, contact, house_stay, family_members, earning_source, additional_info,
                surveyor_id, family_id, alt_contact, interest_in_admission, timestamp, other_earning_source_input, need_assistance, services_needed,
                book_appointment, need_job_assistance, location_id)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14, $15, $16, $17, $18)", [
            $parentName,
            $nz($sv('address')),
            $contact,
            $nz($sv('houseStay')),
            $sv('familyMembers') !== '' ? (int) $sv('familyMembers') : null,
            $nz($sv('earningSource')),
            $nz($sv('additionalInfo')),
            $associatenumber,
            $familyId,
            $nz($alt),
            $interest,
            $now,
            $sv('earningSource') === 'other' ? $nz($sv('otherEarningSourceInput')) : null,
            $needAssistance,
            $services ? json_encode($services) : null,
            $bookAppointment,
            $needJob,
            $locationId
        ]);
        if (!$r) throw new Exception('survey: ' . pg_last_error($con));

        // citizen services appointment: a public health record for the respondent, then the appointment
        if ($bookAppointment === 'yes' && $services) {
            $dob = $sv('dob');
            if (!$validDate($dob)) {
                $age = (int) $sv('appointmentAge');
                $dob = ($age >= 1 && $age <= 120) ? (date('Y') - $age) . '-01-01' : null;   // age only: 1 January of the birth year
            }
            $photoUrl = null;
            $photo = (string) ($_POST['photo_data'] ?? '');
            if (preg_match('#^data:image/jpeg;base64,#', $photo)) {
                $bin = base64_decode(str_replace(' ', '+', substr($photo, strpos($photo, ',') + 1)), true);
                if ($bin !== false && strlen($bin) > 100) {
                    $tmp = sys_get_temp_dir() . '/survey_' . $contact . '_' . time() . '.jpg';
                    file_put_contents($tmp, $bin);
                    $photoUrl = uploadeToDrive(
                        ['name' => 'profile_' . $contact . '_' . time() . '.jpg', 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)],
                        '1LtKZNkfWzxrgMTN2GSHF1O-d6AmFsLRD',
                        'profile_' . $contact
                    ) ?: null;
                    @unlink($tmp);
                }
            }
            $p = pg_query_params(
                $con,
                "INSERT INTO public_health_records (contact_number, name, email, date_of_birth, gender, referral_source, profile_photo,
                    registration_completed, created_at, location_id)
                VALUES ($1, $2, $3, $4, $5, 'Survey', $6, true, $7, $8) RETURNING id",
                [$contact, $parentName, $nz($sv('email')), $dob, $nz($sv('gender')), $photoUrl, $now, $locationId]
            );
            if (!$p) throw new Exception('health record: ' . pg_last_error($con));
            $beneficiary = pg_fetch_result($p, 0, 0);
            if ($validDate($sv('appointmentDate')) && $sv('appointmentTime') !== '') {
                $a = pg_query_params(
                    $con,
                    "INSERT INTO appointments (beneficiary_id, appointment_for, appointment_date, appointment_time, created_by) VALUES ($1, $2, $3, $4, $5)",
                    [$beneficiary, implode(', ', $services), $sv('appointmentDate'), $sv('appointmentTime'), $associatenumber]
                );
                if (!$a) throw new Exception('appointment: ' . pg_last_error($con));
            }
        }

        // children interested in admission
        $kids = 0;
        if ($interest === 'yes') {
            foreach ((array) ($_POST['students'] ?? []) as $s) {
                $name = trim((string) ($s['name'] ?? ''));
                if ($name === '') continue;
                $t = fn($k) => ($v = trim((string) ($s[$k] ?? ''))) === '' ? null : $v;
                $going = $t('already_going_school');
                $coach = $t('already_coaching');
                $r = pg_query_params(
                    $con,
                    "INSERT INTO student_data (family_id, student_name, age, gender, grade, already_going_school, school_type, already_coaching, coaching_name)
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)",
                    [$familyId, $name, $t('age') !== null ? (int) $t('age') : null, $t('gender'), $t('grade'), $going, $going === 'yes' ? $t('school_type') : null, $coach, $coach === 'yes' ? $t('coaching_name') : null]
                );
                if (!$r) throw new Exception('student: ' . pg_last_error($con));
                $kids++;
            }
        }

        // family members who want help finding a job (name, date of birth, contact and education are needed)
        $jobs = 0;
        if ($needJob === 'yes') {
            foreach ((array) ($_POST['jobSeekers'] ?? []) as $j) {
                $t = fn($k) => ($v = trim((string) ($j[$k] ?? ''))) === '' ? null : $v;
                $jc = preg_replace('/\D/', '', (string) $t('contact'));
                if (!$t('name') || !$validDate((string) $t('dob')) || !preg_match('/^\d{10}$/', $jc) || !(int) $t('education')) continue;
                $r = pg_query_params(
                    $con,
                    "INSERT INTO job_seeker_data (family_id, name, dob, contact, education, skills, preferences, created_at, email)
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)",
                    [$familyId, $t('name'), $t('dob'), $jc, (int) $t('education'), $t('skills'), $t('preferences'), $now, $t('email')]
                );
                if (!$r) throw new Exception('job seeker: ' . pg_last_error($con));
                $jobs++;
            }
        }
        pg_query($con, 'COMMIT');
        $extra = array_filter([
            $kids ? $kids . ' child' . ($kids === 1 ? '' : 'ren') . ' for admission' : '',
            $jobs ? $jobs . ' job seeker' . ($jobs === 1 ? '' : 's') : '',
            $bookAppointment === 'yes' ? 'an appointment' : ''
        ]);
        sv_back(true, 'Survey saved for ' . $parentName . ($extra ? ' with ' . implode(', ', $extra) : '') . '.');
    } catch (Throwable $e) {
        pg_query($con, 'ROLLBACK');
        error_log('survey save failed: ' . $e->getMessage());
        sv_back(false, 'Could not save the survey. Nothing was saved, please try again.');
    }
}

$flash = $_SESSION['survey_flash'] ?? null;
unset($_SESSION['survey_flash']);
$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$mine = pg_fetch_row(pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE timestamp::date = CURRENT_DATE), COUNT(*) FILTER (WHERE timestamp >= date_trunc('month', CURRENT_DATE)) FROM survey_data WHERE surveyor_id = $1", [$associatenumber])) ?: [0, 0];
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$earning = [
    'agriculture' => 'Agriculture',
    'business' => 'Business',
    'government_job' => 'Government job',
    'private_job' => 'Private job',
    'Construction Worker' => 'Construction worker',
    'Electrician' => 'Electrician',
    'Plumber' => 'Plumber',
    'Carpenter' => 'Carpenter',
    'Welder' => 'Welder',
    'Mechanic' => 'Mechanic',
    'Painter' => 'Painter',
    'Mason' => 'Mason',
    'Roofer' => 'Roofer',
    'Landscaper' => 'Landscaper',
    'Janitor' => 'Janitor',
    'Factory Worker' => 'Factory worker',
    'Warehouse Worker' => 'Warehouse worker',
    'Truck Driver' => 'Truck driver',
    'Delivery Driver' => 'Delivery driver',
    'other' => 'Other'
];
$grades = ['Nursery', 'LKG', 'UKG', 'Class 1', 'Class 2', 'Class 3', 'Class 4', 'Class 5', 'Class 6', 'Class 7', 'Class 8', 'Class 9', 'Class 10', 'Class 11', 'Class 12'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .sv-wrap {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 280px;
            gap: 18px;
            align-items: start;
            max-width: 1180px;
        }

        @media (max-width: 991px) {
            .sv-wrap {
                grid-template-columns: 1fr;
            }

            .sv-side {
                position: static !important;
            }
        }

        .sv-sec {
            background: #fff;
            border: 1px solid var(--rm-line);
            border-radius: var(--rm-radius);
            margin-bottom: 14px;
            scroll-margin-top: 80px;
        }

        .sv-sec>.hd {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 13px 18px;
            border-bottom: 1px solid var(--rm-line);
        }

        .sv-sec>.hd h2 {
            font-size: 1.02rem;
            font-weight: 650;
            margin: 0;
        }

        .sv-sec>.hd .s {
            color: var(--rm-sub);
            font-size: .82rem;
        }

        .sv-sec>.bd {
            padding: 16px 18px;
        }

        .sv-step {
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: var(--rm-brand-soft);
            color: var(--rm-brand);
            font-weight: 700;
            font-size: .82rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: none;
        }

        .sv-sec .form-label {
            font-size: .84rem;
            font-weight: 600;
            margin-bottom: 4px;
        }

        .sv-sec .form-label.req::after {
            content: ' *';
            color: #c0392b;
        }

        .sv-q {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .sv-q>span {
            font-weight: 600;
            font-size: .92rem;
        }

        .sv-yn {
            display: inline-flex;
            border: 1px solid #d0d7e2;
            border-radius: 9px;
            overflow: hidden;
        }

        .sv-yn input {
            display: none;
        }

        .sv-yn label {
            padding: 6px 18px;
            font-size: .88rem;
            font-weight: 600;
            color: #5f6368;
            cursor: pointer;
            margin: 0;
            background: #fff;
        }

        .sv-yn label+input+label {
            border-left: 1px solid #d0d7e2;
        }

        .sv-yn input:checked+label {
            background: var(--rm-brand-soft);
            color: var(--rm-brand);
        }

        .sv-yn.invalid {
            border-color: #dc3545;
            box-shadow: 0 0 0 3px rgba(220, 53, 69, .12);
        }

        .sv-more {
            margin-top: 14px;
            padding-top: 14px;
            border-top: 1px dashed var(--rm-line);
        }

        .sv-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .sv-chips input {
            display: none;
        }

        .sv-chips label {
            border: 1px solid #d0d7e2;
            border-radius: 999px;
            padding: 5px 14px;
            font-size: .86rem;
            cursor: pointer;
            margin: 0;
            background: #fff;
        }

        .sv-chips input:checked+label {
            background: var(--rm-brand-soft);
            border-color: #b9cbf3;
            color: var(--rm-brand);
            font-weight: 600;
        }

        .sv-person {
            border: 1px solid var(--rm-line);
            border-radius: 12px;
            padding: 14px;
            margin-bottom: 12px;
            background: #fcfdfe;
        }

        .sv-person-h {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }

        .sv-person-h b {
            font-size: .9rem;
        }

        .sv-hint {
            font-size: .76rem;
            color: var(--rm-sub);
            margin-top: 3px;
        }

        .sv-hint.bad {
            color: #c0392b;
        }

        .sv-photo {
            display: flex;
            gap: 12px;
            align-items: center;
        }

        .sv-photo img {
            width: 64px;
            height: 64px;
            border-radius: 10px;
            object-fit: cover;
            border: 1px solid var(--rm-line);
            display: none;
        }

        .sv-side {
            position: sticky;
            top: 80px;
        }

        .sv-side .card-x {
            background: #fff;
            border: 1px solid var(--rm-line);
            border-radius: var(--rm-radius);
            padding: 14px 16px;
            margin-bottom: 12px;
        }

        .sv-side h3 {
            font-size: .78rem;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: var(--rm-sub);
            margin: 0 0 10px;
            font-weight: 600;
        }

        .sv-check {
            list-style: none;
            padding: 0;
            margin: 0 0 12px;
        }

        .sv-check li {
            display: flex;
            gap: 8px;
            align-items: flex-start;
            padding: 5px 0;
            font-size: .86rem;
            cursor: pointer;
        }

        .sv-check li i {
            color: #c3cad6;
            margin-top: 2px;
        }

        .sv-check li.done i {
            color: #1e8e3e;
        }

        .sv-check li small {
            display: block;
            color: var(--rm-sub);
            font-size: .76rem;
        }

        .sv-me {
            font-size: .8rem;
            color: var(--rm-sub);
        }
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
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show" style="max-width:1180px"><i class="bi <?= $flash[0] ? 'bi-check2-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <form method="post" id="surveyForm" novalidate>
                <div class="sv-wrap">
                    <div>
                        <!-- 1. Family -->
                        <div class="sv-sec" id="secFamily">
                            <div class="hd"><span class="sv-step">1</span>
                                <h2>Family</h2><span class="s">The person you are talking to and their household</span>
                            </div>
                            <div class="bd row g-3">
                                <div class="col-md-7"><label class="form-label req" for="parentName">Respondent name</label><input type="text" class="form-control" id="parentName" name="parentName" maxlength="120" required></div>
                                <div class="col-md-5"><label class="form-label req" for="location">Centre</label>
                                    <select class="form-select" id="location" name="location" required>
                                        <option value="">Choose</option><?php foreach ($locations as $l): ?><option value="<?= (int) $l['id'] ?>"><?= $h($l['name']) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12"><label class="form-label req" for="address">Address</label>
                                    <textarea class="form-control" id="address" name="address" rows="2" maxlength="500" required></textarea>
                                    <button type="button" class="btn btn-link btn-sm px-0" id="getAddressBtn"><i class="bi bi-geo-alt"></i> Use my current location</button>
                                </div>
                                <div class="col-md-6"><label class="form-label req" for="contact">Contact number</label><input type="tel" class="form-control" id="contact" name="contact" inputmode="numeric" maxlength="10" pattern="[0-9]{10}" placeholder="10 digits" required></div>
                                <div class="col-md-6"><label class="form-label" for="altcontact">Other contact number</label><input type="tel" class="form-control" id="altcontact" name="altcontact" inputmode="numeric" maxlength="10" pattern="[0-9]{10}" placeholder="10 digits"></div>
                                <div class="col-md-4"><label class="form-label" for="houseStay">Living in this house for</label>
                                    <select class="form-select" id="houseStay" name="houseStay">
                                        <option value="">Choose</option>
                                        <option value="<1">Less than 1 year</option>
                                        <option value="1">1 year</option>
                                        <option value="2">2 years</option>
                                        <option value="3">3 years</option>
                                        <option value="4">4 years</option>
                                        <option value="5">5 years</option>
                                        <option value=">5">More than 5 years</option>
                                    </select>
                                </div>
                                <div class="col-md-3"><label class="form-label" for="familyMembers">Family members</label><input type="number" class="form-control" id="familyMembers" name="familyMembers" min="1" max="50"></div>
                                <div class="col-md-5"><label class="form-label" for="earningSource">Main source of income</label>
                                    <select class="form-select" id="earningSource" name="earningSource">
                                        <option value="">Choose</option><?php foreach ($earning as $v => $l): ?><option value="<?= $h($v) ?>"><?= $h($l) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12" id="otherEarningSource" hidden><label class="form-label req" for="otherEarningSourceInput">Other source of income</label><input type="text" class="form-control" id="otherEarningSourceInput" name="otherEarningSourceInput" maxlength="120"></div>
                                <div class="col-12"><label class="form-label" for="additionalInfo">Notes</label><textarea class="form-control" id="additionalInfo" name="additionalInfo" rows="2" maxlength="1000" placeholder="Anything else worth noting about the family"></textarea></div>
                            </div>
                        </div>

                        <!-- 2. Citizen services -->
                        <div class="sv-sec" id="secServices">
                            <div class="hd"><span class="sv-step">2</span>
                                <h2>Citizen services</h2><span class="s">Aadhaar, PAN, Shram card, ABHA and similar</span>
                            </div>
                            <div class="bd">
                                <div class="sv-q"><span>Does the family need help with any citizen service?</span>
                                    <span class="sv-yn" data-yn="needAssistance"><input type="radio" name="needAssistance" id="na_n" value="no"><label for="na_n">No</label><input type="radio" name="needAssistance" id="na_y" value="yes"><label for="na_y">Yes</label></span>
                                </div>
                                <div class="sv-more" id="servicesNeededSection" hidden>
                                    <label class="form-label req">Which services?</label>
                                    <div class="sv-chips" id="serviceChips">
                                        <?php foreach (['Aadhar Card' => 'Aadhaar card', 'PAN Card' => 'PAN card', 'Shram Card' => 'Shram card', 'ABHA Card' => 'ABHA card', 'Other' => 'Other'] as $v => $l): $id = 'svc_' . preg_replace('/\W/', '', $v); ?>
                                            <input type="checkbox" name="servicesNeeded[]" id="<?= $id ?>" value="<?= $h($v) ?>"><label for="<?= $id ?>"><?= $h($l) ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                    <input type="text" class="form-control mt-2" id="otherService" name="otherService" maxlength="120" placeholder="Which other service?" hidden>
                                    <div class="sv-q mt-3"><span>Book an appointment for these services?</span>
                                        <span class="sv-yn" data-yn="bookAppointment"><input type="radio" name="bookAppointment" id="ba_n" value="no"><label for="ba_n">No</label><input type="radio" name="bookAppointment" id="ba_y" value="yes"><label for="ba_y">Yes</label></span>
                                    </div>
                                    <div class="sv-more row g-3" id="personalInfoSection" hidden>
                                        <div class="col-12 sv-hint" style="margin-top:0">The appointment is booked for the respondent (<span class="js-resp">the person named above</span>).</div>
                                        <div class="col-md-6" id="dobContainer"><label class="form-label req" for="dob">Date of birth</label><input type="date" class="form-control" id="dob" name="dob" max="<?= date('Y-m-d') ?>">
                                            <div class="sv-hint">Age: <span id="displayAge">–</span></div>
                                        </div>
                                        <div class="col-md-6" id="ageContainer" hidden><label class="form-label req" for="appointmentAge">Age</label><input type="number" class="form-control" id="appointmentAge" name="appointmentAge" min="1" max="120">
                                            <div class="sv-hint">Saved as 1 January <span id="displayDOB">–</span></div>
                                        </div>
                                        <div class="col-md-6 d-flex align-items-end">
                                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="dontKnowDob"><label class="form-check-label small" for="dontKnowDob">Date of birth not known, enter age</label></div>
                                        </div>
                                        <div class="col-md-6"><label class="form-label req" for="gender">Gender</label><select class="form-select" id="gender" name="gender">
                                                <option value="">Choose</option>
                                                <option value="Male">Male</option>
                                                <option value="Female">Female</option>
                                                <option value="Other">Other</option>
                                                <option value="Prefer not to say">Prefer not to say</option>
                                            </select></div>
                                        <div class="col-md-6"><label class="form-label" for="email">Email</label><input type="email" class="form-control" id="email" name="email" maxlength="120"></div>
                                        <div class="col-md-6"><label class="form-label req" for="appointmentDate">Appointment date</label><input type="date" class="form-control" id="appointmentDate" name="appointmentDate" min="<?= date('Y-m-d') ?>"></div>
                                        <div class="col-md-6"><label class="form-label req" for="appointmentTime">Appointment time</label><input type="time" class="form-control" id="appointmentTime" name="appointmentTime"></div>
                                        <div class="col-12"><label class="form-label" for="profilePhoto">Photo</label>
                                            <div class="sv-photo"><img id="photoPreview" alt=""><input type="file" class="form-control" id="profilePhoto" accept="image/*" capture="environment"></div>
                                            <input type="hidden" id="photo_data" name="photo_data">
                                            <div class="sv-hint">Take a clear photo of the face. It is made smaller before upload.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Job search help -->
                        <div class="sv-sec" id="secJobs">
                            <div class="hd"><span class="sv-step">3</span>
                                <h2>Job search help</h2><span class="s">Family members aged 18–65 looking for work</span>
                            </div>
                            <div class="bd">
                                <div class="sv-q"><span>Does anyone in the family need help finding a job?</span>
                                    <span class="sv-yn" data-yn="needJobAssistance"><input type="radio" name="needJobAssistance" id="nj_n" value="no"><label for="nj_n">No</label><input type="radio" name="needJobAssistance" id="nj_y" value="yes"><label for="nj_y">Yes</label></span>
                                </div>
                                <div class="sv-more" id="jobSeekerSection" hidden>
                                    <div id="jobSeekerRows"></div>
                                    <button type="button" class="btn btn-outline-primary btn-sm" id="addJob"><i class="bi bi-plus-lg"></i> Add another person</button>
                                </div>
                            </div>
                        </div>

                        <!-- 4. Admission -->
                        <div class="sv-sec" id="secAdmission">
                            <div class="hd"><span class="sv-step">4</span>
                                <h2>Admission</h2><span class="s">Children who may join the school</span>
                            </div>
                            <div class="bd">
                                <div class="sv-q"><span>Is the family interested in admission for a child?</span>
                                    <span class="sv-yn" data-yn="interestInAdmission"><input type="radio" name="interestInAdmission" id="ia_n" value="no"><label for="ia_n">No</label><input type="radio" name="interestInAdmission" id="ia_y" value="yes"><label for="ia_y">Yes</label></span>
                                </div>
                                <div class="sv-more" id="studentsContainer" hidden>
                                    <div id="studentRows"></div>
                                    <button type="button" class="btn btn-outline-primary btn-sm" id="addKid"><i class="bi bi-plus-lg"></i> Add another child</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- side panel -->
                    <aside class="sv-side">
                        <div class="card-x">
                            <h3>This survey</h3>
                            <ul class="sv-check" id="svCheck">
                                <li data-go="secFamily"><i class="bi bi-check-circle-fill"></i>
                                    <div>Family<small id="ckFamily">Name, centre, address, contact</small></div>
                                </li>
                                <li data-go="secServices"><i class="bi bi-check-circle-fill"></i>
                                    <div>Citizen services<small id="ckServices">Not answered</small></div>
                                </li>
                                <li data-go="secJobs"><i class="bi bi-check-circle-fill"></i>
                                    <div>Job search help<small id="ckJobs">Not answered</small></div>
                                </li>
                                <li data-go="secAdmission"><i class="bi bi-check-circle-fill"></i>
                                    <div>Admission<small id="ckAdmission">Not answered</small></div>
                                </li>
                            </ul>
                            <button type="submit" class="btn btn-primary w-100" id="submitBtn"><i class="bi bi-check2"></i> Save survey</button>
                        </div>
                        <div class="card-x sv-me">
                            Surveyor: <b><?= $h($fullname) ?></b> (<?= $h($associatenumber) ?>)<br>
                            Your surveys: <b><?= (int) $mine[0] ?></b> today · <b><?= (int) $mine[1] ?></b> this month
                        </div>
                    </aside>
                </div>
            </form>
        </section>
    </main>

    <template id="tplKid">
        <div class="sv-person kid">
            <div class="sv-person-h"><b class="num">Child</b><button type="button" class="btn btn-link btn-sm text-danger p-0 js-rm"><i class="bi bi-x-lg"></i> Remove</button></div>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label req">Name</label><input type="text" class="form-control" data-n="name" maxlength="120"></div>
                <div class="col-md-2"><label class="form-label req">Age</label><input type="number" class="form-control" data-n="age" min="1" max="25"></div>
                <div class="col-md-4"><label class="form-label req">Gender</label><select class="form-select" data-n="gender">
                        <option value="">Choose</option>
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                        <option value="Binary">Other</option>
                        <option value="Prefer not to say">Prefer not to say</option>
                    </select></div>
                <div class="col-md-4"><label class="form-label req">Class for admission</label><select class="form-select" data-n="grade">
                        <option value="">Choose</option><?php foreach ($grades as $g): ?><option value="<?= $h($g) ?>"><?= $h($g) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-md-4"><label class="form-label req">Goes to school now?</label><select class="form-select" data-n="already_going_school">
                        <option value="">Choose</option>
                        <option value="yes">Yes</option>
                        <option value="no">No</option>
                    </select></div>
                <div class="col-md-4 js-school" hidden><label class="form-label">Type of school</label><select class="form-select" data-n="school_type">
                        <option value="">Choose</option>
                        <option value="private">Private</option>
                        <option value="government">Government</option>
                    </select></div>
                <div class="col-md-4"><label class="form-label req">Goes to coaching now?</label><select class="form-select" data-n="already_coaching">
                        <option value="">Choose</option>
                        <option value="yes">Yes</option>
                        <option value="no">No</option>
                    </select></div>
                <div class="col-md-8 js-coach" hidden><label class="form-label">Name of the coaching</label><input type="text" class="form-control" data-n="coaching_name" maxlength="120"></div>
            </div>
        </div>
    </template>
    <template id="tplJob">
        <div class="sv-person job">
            <div class="sv-person-h"><b class="num">Person</b><button type="button" class="btn btn-link btn-sm text-danger p-0 js-rm"><i class="bi bi-x-lg"></i> Remove</button></div>
            <div class="form-check mb-2"><input class="form-check-input js-same" type="checkbox"><label class="form-check-label small">This is the respondent (copy name and contact)</label></div>
            <div class="row g-3">
                <div class="col-md-5"><label class="form-label req">Name</label><input type="text" class="form-control" data-n="name" maxlength="120"></div>
                <div class="col-md-3"><label class="form-label req">Date of birth</label><input type="date" class="form-control" data-n="dob" max="<?= date('Y-m-d') ?>">
                    <div class="sv-hint js-age">Age: –</div>
                </div>
                <div class="col-md-4"><label class="form-label req">Contact number</label><input type="tel" class="form-control" data-n="contact" inputmode="numeric" maxlength="10" pattern="[0-9]{10}" placeholder="10 digits"></div>
                <div class="col-md-6"><label class="form-label">Email</label><input type="email" class="form-control" data-n="email" maxlength="120"></div>
                <div class="col-md-6"><label class="form-label req">Education</label><select class="form-select js-edu" data-n="education">
                        <option value="">Loading…</option>
                    </select></div>
                <div class="col-12"><label class="form-label">Skills and experience</label><input type="text" class="form-control" data-n="skills" maxlength="300" placeholder="e.g. computer, driving, tailoring, sales"></div>
                <div class="col-12"><label class="form-label">Job preferences</label><textarea class="form-control" data-n="preferences" rows="2" maxlength="500" placeholder="e.g. full-time or part-time, kind of work, area"></textarea></div>
            </div>
        </div>
    </template>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (() => {
            const $ = id => document.getElementById(id),
                form = $('surveyForm');
            const yn = name => (form.querySelector(`input[name="${name}"]:checked`) || {}).value || '';
            const show = (el, on) => {
                el.hidden = !on;
            };
            const ageOf = d => {
                const b = new Date(d),
                    t = new Date();
                if (isNaN(b) || b > t) return null;
                let a = t.getFullYear() - b.getFullYear();
                const m = t.getMonth() - b.getMonth();
                if (m < 0 || (m === 0 && t.getDate() < b.getDate())) a--;
                return a;
            };

            /* ---------- family */
            $('earningSource').addEventListener('change', e => {
                show($('otherEarningSource'), e.target.value === 'other');
                $('otherEarningSourceInput').required = e.target.value === 'other';
            });
            $('parentName').addEventListener('input', () => document.querySelectorAll('.js-resp').forEach(s => s.textContent = $('parentName').value.trim() || 'the person named above'));
            ['contact', 'altcontact'].forEach(id => $(id).addEventListener('input', e => e.target.value = e.target.value.replace(/\D/g, '').slice(0, 10)));
            // address from the device location (Google Maps is loaded only when needed)
            $('getAddressBtn').addEventListener('click', () => {
                if (!navigator.geolocation) return alert('This device cannot share its location.');
                const btn = $('getAddressBtn');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Finding address…';
                const done = () => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-geo-alt"></i> Use my current location';
                };
                const geocode = pos => new google.maps.Geocoder().geocode({
                    location: {
                        lat: pos.coords.latitude,
                        lng: pos.coords.longitude
                    }
                }, (res, st) => {
                    done();
                    if (st === 'OK' && res[0]) $('address').value = res[0].formatted_address;
                    else alert('Could not find the address (' + st + '). Please type it.');
                });
                navigator.geolocation.getCurrentPosition(pos => {
                    if (window.google && google.maps) return geocode(pos);
                    const s = document.createElement('script');
                    s.src = 'https://maps.googleapis.com/maps/api/js?key=<?= rawurlencode((string) ($_ENV['GOOGLE_LOCATION_API_KEY'] ?? '')) ?>';
                    s.onload = () => geocode(pos);
                    s.onerror = () => {
                        done();
                        alert('Could not load maps. Please type the address.');
                    };
                    document.head.appendChild(s);
                }, () => {
                    done();
                    alert('Location permission was not given. Please type the address.');
                }, {
                    enableHighAccuracy: true,
                    timeout: 15000
                });
            });

            /* ---------- citizen services ---------- */
            const svcSync = () => {
                const need = yn('needAssistance') === 'yes';
                if (!need) {
                    form.querySelectorAll('input[name=bookAppointment]').forEach(r => r.checked = false);
                }
                const book = need && yn('bookAppointment') === 'yes';

                show($('servicesNeededSection'), need);
                show($('personalInfoSection'), book);
                show($('otherService'), need && $('svc_Other').checked);
                $('otherService').required = need && $('svc_Other').checked;

                const dk = $('dontKnowDob').checked;
                show($('dobContainer'), !dk);
                show($('ageContainer'), dk);

                $('dob').required = book && !dk;
                $('appointmentAge').required = book && dk;
                ['gender', 'appointmentDate', 'appointmentTime'].forEach(id => $(id).required = book);

                if (!need) {
                    document.querySelectorAll('#serviceChips input').forEach(c => c.checked = false);
                    ['dob', 'appointmentAge', 'gender', 'appointmentDate', 'appointmentTime', 'email'].forEach(id => {
                        const el = $(id);
                        if (el) {
                            el.value = '';
                            el.required = false;
                        }
                    });
                    $('dontKnowDob').checked = false;
                    $('photo_data').value = '';
                    $('photoPreview').style.display = 'none';
                }

                summary();
            };
            form.querySelectorAll('input[name=needAssistance], input[name=bookAppointment], #serviceChips input, #dontKnowDob').forEach(el => el.addEventListener('change', svcSync));
            $('dob').addEventListener('change', () => {
                const a = ageOf($('dob').value);
                $('displayAge').textContent = a === null ? '–' : a;
            });
            $('appointmentAge').addEventListener('input', () => {
                const a = parseInt($('appointmentAge').value, 10);
                $('displayDOB').textContent = a >= 1 && a <= 120 ? new Date().getFullYear() - a : '–';
            });
            // photo: shrink to at most 900 px and save as JPEG in the hidden field
            $('profilePhoto').addEventListener('change', e => {
                const f = e.target.files[0];
                if (!f) {
                    $('photo_data').value = '';
                    $('photoPreview').style.display = 'none';
                    return;
                }
                const img = new Image(),
                    url = URL.createObjectURL(f);
                img.onload = () => {
                    const k = Math.min(1, 900 / Math.max(img.width, img.height)),
                        c = document.createElement('canvas');
                    c.width = Math.round(img.width * k);
                    c.height = Math.round(img.height * k);
                    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                    const data = c.toDataURL('image/jpeg', 0.85);
                    $('photo_data').value = data;
                    $('photoPreview').src = data;
                    $('photoPreview').style.display = 'block';
                    URL.revokeObjectURL(url);
                };
                img.src = url;
            });

            /* ---------- people rows (children, job seekers) */
            let seq = 0,
                eduCache = null;
            const renumber = (box, word) => box.querySelectorAll('.sv-person').forEach((p, i, all) => {
                p.querySelector('.num').textContent = word + (all.length > 1 ? ' ' + (i + 1) : '');
                p.querySelector('.js-rm').hidden = all.length === 1;
            });

            function addPerson(box, tpl, prefix, word) {
                const n = ++seq,
                    el = $(tpl).content.firstElementChild.cloneNode(true);
                el.querySelectorAll('[data-n]').forEach(f => {
                    f.name = `${prefix}[${n}][${f.dataset.n}]`;
                    f.id = `${prefix}_${n}_${f.dataset.n}`;
                    const l = f.closest('div').querySelector('label');
                    if (l) l.htmlFor = f.id;
                });
                el.querySelector('.js-rm').addEventListener('click', () => {
                    el.remove();
                    renumber(box, word);
                    summary();
                });
                box.appendChild(el);
                renumber(box, word);
                return el;
            }
            // children
            const kidBox = $('studentRows');
            const addKid = () => {
                const el = addPerson(kidBox, 'tplKid', 'students', 'Child');
                const going = el.querySelector('[data-n=already_going_school]'),
                    coach = el.querySelector('[data-n=already_coaching]');
                going.addEventListener('change', () => show(el.querySelector('.js-school'), going.value === 'yes'));
                coach.addEventListener('change', () => show(el.querySelector('.js-coach'), coach.value === 'yes'));
                el.querySelector('[data-n=name]').addEventListener('input', summary);
            };
            $('addKid').addEventListener('click', addKid);
            // job seekers
            const jobBox = $('jobSeekerRows');
            const loadEdu = sel => {
                const fill = list => {
                    sel.innerHTML = '<option value="">Choose</option>' + list.map(e => `<option value="${e.id}">${String(e.name).replace(/[<>&"]/g, '')}</option>`).join('');
                };
                if (eduCache) return fill(eduCache);
                fetch(location.origin + '/job-api/get_education_levels.php').then(r => r.json())
                    .then(d => {
                        if (d.success && d.data && d.data.length) {
                            eduCache = d.data;
                            fill(eduCache);
                            document.querySelectorAll('.js-edu').forEach(s => {
                                if (s.options.length < 2) fill(eduCache);
                            });
                        } else sel.innerHTML = '<option value="">No education levels found</option>';
                    })
                    .catch(() => {
                        sel.innerHTML = '<option value="">Could not load, reload the page</option>';
                    });
            };
            const addJob = () => {
                const el = addPerson(jobBox, 'tplJob', 'jobSeekers', 'Person');
                const dob = el.querySelector('[data-n=dob]'),
                    hint = el.querySelector('.js-age'),
                    name = el.querySelector('[data-n=name]'),
                    ph = el.querySelector('[data-n=contact]');
                ph.addEventListener('input', () => ph.value = ph.value.replace(/\D/g, '').slice(0, 10));
                dob.addEventListener('change', () => {
                    const a = ageOf(dob.value);
                    hint.textContent = a === null ? 'Age: –' : 'Age: ' + a + (a < 18 ? ' (must be at least 18)' : a > 65 ? ' (must be 65 or under)' : '');
                    hint.classList.toggle('bad', a !== null && (a < 18 || a > 65));
                });
                el.querySelector('.js-same').addEventListener('change', e => {
                    name.value = e.target.checked ? $('parentName').value : '';
                    ph.value = e.target.checked ? $('contact').value : '';
                });
                loadEdu(el.querySelector('.js-edu'));
                name.addEventListener('input', summary);
            };
            $('addJob').addEventListener('click', addJob);
            const peopleSync = () => {
                const job = yn('needJobAssistance') === 'yes';
                const kid = yn('interestInAdmission') === 'yes';

                show($('jobSeekerSection'), job);
                show($('studentsContainer'), kid);

                if (job && !jobBox.children.length) addJob();
                if (kid && !kidBox.children.length) addKid();

                // required only while the section is open
                jobBox.querySelectorAll('[data-n=name],[data-n=dob],[data-n=contact],[data-n=education]')
                    .forEach(f => f.required = job);

                kidBox.querySelectorAll('[data-n=name],[data-n=age],[data-n=gender],[data-n=grade],[data-n=already_going_school],[data-n=already_coaching]')
                    .forEach(f => f.required = kid);

                // Clear out rows when "No" is selected so hidden fields never block submit
                if (!job) jobBox.innerHTML = '';
                if (!kid) kidBox.innerHTML = '';

                summary();
            };
            // Before "No" clears the people already entered, ask. Rows with nothing typed are cleared without asking.
            const filledRows = box => [...box.querySelectorAll('.sv-person')].filter(p =>
                [...p.querySelectorAll('[data-n]')].some(f => f.type !== 'checkbox' && f.type !== 'radio' && String(f.value || '').trim() !== '')).length;
            form.querySelectorAll('input[name=needJobAssistance], input[name=interestInAdmission]').forEach(el => el.addEventListener('change', () => {
                if (el.value === 'no') {
                    const isJob = el.name === 'needJobAssistance';
                    const n = filledRows(isJob ? jobBox : kidBox);
                    const what = isJob ? (n === 1 ? 'job seeker' : 'job seekers') : (n === 1 ? 'child' : 'children');
                    if (n && !confirm(`You have entered ${n} ${what}. Remove ${n === 1 ? 'this entry' : 'them'}?\n\nOK = remove · Cancel = keep`)) {
                        form.querySelector(`input[name=${el.name}][value=yes]`).checked = true;
                        return;
                    }
                }
                peopleSync();
            }));
            ['addJob', 'addKid'].forEach(id => $(id).addEventListener('click', peopleSync));

            /* ---------- side panel */
            function summary() {
                const fam = ['parentName', 'location', 'address'].every(id => $(id).value.trim()) && /^\d{10}$/.test($('contact').value);
                const li = id => document.querySelector(`#svCheck li[data-go="${id}"]`);
                li('secFamily').classList.toggle('done', fam);
                $('ckFamily').textContent = fam ? $('parentName').value.trim() : 'Name, centre, address, contact';
                const na = yn('needAssistance'),
                    svc = [...document.querySelectorAll('#serviceChips input:checked')].map(c => c.nextElementSibling.textContent);
                li('secServices').classList.toggle('done', na === 'no' || (na === 'yes' && svc.length > 0));
                $('ckServices').textContent = na === '' ? 'Not answered' : na === 'no' ? 'No help needed' : (svc.length ? svc.join(', ') : 'Choose the services') + (yn('bookAppointment') === 'yes' ? ' · appointment' : '');
                const nj = yn('needJobAssistance'),
                    jn = jobBox.querySelectorAll('.sv-person').length;
                li('secJobs').classList.toggle('done', nj !== '');
                $('ckJobs').textContent = nj === '' ? 'Not answered' : nj === 'no' ? 'No' : jn + ' person' + (jn === 1 ? '' : 's');
                const ia = yn('interestInAdmission'),
                    kn = kidBox.querySelectorAll('.sv-person').length;
                li('secAdmission').classList.toggle('done', ia !== '');
                $('ckAdmission').textContent = ia === '' ? 'Not answered' : ia === 'no' ? 'No' : kn + ' child' + (kn === 1 ? '' : 'ren');
            }
            ['parentName', 'location', 'address', 'contact'].forEach(id => $(id).addEventListener('input', summary));
            $('location').addEventListener('change', summary);
            document.querySelectorAll('#svCheck li').forEach(li => li.addEventListener('click', () => $(li.dataset.go).scrollIntoView({
                behavior: 'smooth'
            })));

            /* ---------- check before saving */
            form.addEventListener('submit', e => {
                document.querySelectorAll('.sv-yn').forEach(g => g.classList.remove('invalid'));
                const fail = (el, msg) => {
                    e.preventDefault();
                    if (msg) alert(msg);
                    (el.closest('.sv-sec') || el).scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                    setTimeout(() => el.focus && el.focus(), 400);
                    return false;
                };
                // Make sure hidden/dependent fields don't block validation
                svcSync();
                peopleSync();

                for (const g of document.querySelectorAll('.sv-yn')) {
                    const key = g.dataset.yn;
                    // Skip bookAppointment when Citizen services is "No"
                    if (key === 'bookAppointment' && yn('needAssistance') !== 'yes') continue;
                    if (!yn(key)) {
                        g.classList.add('invalid');
                        return fail(g, 'Please answer: ' + g.closest('.sv-q').firstElementChild.textContent);
                    }
                }
                if (yn('needAssistance') === 'yes' && !document.querySelector('#serviceChips input:checked')) {
                    return fail($('serviceChips'), 'Choose at least one citizen service.');
                }
                if (!form.checkValidity()) {
                    const bad = form.querySelector(':invalid');
                    fail(bad, '');
                    setTimeout(() => bad.reportValidity(), 450);
                    return;
                }
                for (const [i, p] of [...jobBox.querySelectorAll('.sv-person')].entries()) {
                    if (yn('needJobAssistance') !== 'yes') break;
                    const a = ageOf(p.querySelector('[data-n=dob]').value);
                    if (a === null || a < 18 || a > 65) return fail(p.querySelector('[data-n=dob]'), `Job seeker ${i + 1} must be between 18 and 65 years old.`);
                }
                const b = $('submitBtn');
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });
            form.querySelectorAll('.sv-yn input').forEach(r => r.addEventListener('change', () => r.closest('.sv-yn').classList.remove('invalid')));
            summary();
        })();
    </script>
</body>

</html>