<?php

/**
 * Profile (hrms.php) field rules: allowed values, normalisation and validation.
 * Used by the hrms.php save handler so bad data can't be saved even if the browser checks are bypassed.
 * Keep the option lists in sync with the dropdowns on hrms.php.
 */

const HRMS_BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
const HRMS_RELIGIONS    = ['Hinduism', 'Islam', 'Christianity', 'Sikhism', 'Buddhism', 'Jainism', 'Zoroastrianism', 'Judaism', "Bahá'í Faith", 'Others'];
const HRMS_CASTES       = ['General', 'SC', 'ST', 'OBC', 'EWS', 'Prefer not to disclose'];
const HRMS_EDUQ         = [
    'Bachelor Degree Regular',
    'Bachelor Degree Correspondence',
    'Master Degree',
    'PhD (Doctorate Degree)',
    'Post Doctorate or 5 years experience',
    'Culture, Art & Sports etc.',
    'Class 12th Pass'
];
const HRMS_WORK_MODES   = ['Online', 'Offline', 'Hybrid'];
const HRMS_SHIFTS       = ['Morning', 'Afternoon'];
const HRMS_ENGAGEMENTS  = ['Employee', 'Volunteer', 'Intern', 'Member'];
const HRMS_JOB_TYPES    = ['Full-time', 'Part-time', 'Contractual', 'Voluntary', 'External Associate'];
const HRMS_STATUSES     = ['Active', 'Inactive', 'In Progress'];
const HRMS_PROJECTS     = ['hvco_1_month', 'hvco_3_month', 'srijan'];

const HRMS_LABELS = [
    'phone' => 'Telephone Number',
    'alt_phone' => 'Telephone Number (Alt)',
    'email' => 'Email Address',
    'alt_email' => 'Email Address (Alt)',
    'currentaddress' => 'Current Address',
    'permanentaddress' => 'Permanent Address',
    'panno' => 'PAN Number',
    'father_name' => "Father's Name",
    'mother_name' => "Mother's Name",
    'blood_group' => 'Blood Group',
    'contact_person1' => 'Emergency Contact Person 1',
    'emergency_contact1' => 'Emergency Contact Number 1',
    'contact_person2' => 'Emergency Contact Person 2',
    'emergency_contact2' => 'Emergency Contact Number 2',
    'religion' => 'Religion',
    'caste' => 'Caste',
    'college_name' => 'College name',
    'enrollment_number' => 'Enrolment Number',
    'eduq' => 'Educational Qualification',
    'mjorsub' => 'Area of Specialization',
    'workexperience' => 'Relevant Previous Experience',
    'linkedin' => 'LinkedIn',
    'doj' => 'Date of Join',
    'basebranch' => 'Base Branch',
    'depb' => 'Deputed Branch',
    'engagement' => 'Type of Association',
    'job_type' => 'Job Type',
    'position' => 'Designation',
    'class' => 'Work Mode',
    'role' => 'Access Role',
    'supervisor' => 'Supervisor',
    'filterstatus' => 'Status',
    'salary' => 'CTC per Annum',
    'absconding' => 'Abscond',
    'shift' => 'Shift',
    'effectivedate' => 'Last Working Day',
    'remarks' => 'Remarks',
    'scode' => 'Scode',
    'photo' => 'Photo',
    'is_paid_membership' => 'Paid Membership',
    'mandatory_training_pending' => 'Mandatory Training Pending',
    'project' => 'Project',
    'raw_photo' => 'Photo',
    'grade' => 'Grade',
    'external_organisation' => 'External Organisation Name',
];

function hrms_label($field)
{
    return HRMS_LABELS[$field] ?? $field;
}

/** Normalise a posted value: trim, collapse inner spaces, field-specific clean-up. Empty -> null. */
function hrms_normalise($field, $value)
{
    if ($value === null) return null;
    $v = trim((string)$value);
    if (in_array($field, ['currentaddress', 'permanentaddress', 'workexperience', 'remarks'], true)) {
        $v = preg_replace("/[ \t]+/", ' ', str_replace("\r\n", "\n", $v));
    } else {
        $v = preg_replace('/\s+/u', ' ', $v);
    }
    if ($v === '') return null;
    switch ($field) {
        case 'phone':
        case 'alt_phone':
        case 'emergency_contact1':
        case 'emergency_contact2':
            $digits = preg_replace('/\D/', '', $v);
            if (strlen($digits) === 12 && str_starts_with($digits, '91')) $digits = substr($digits, 2);   // +91 prefix
            return $digits === '' ? $v : $digits;
        case 'email':
        case 'alt_email':
            return mb_strtolower($v);
        case 'panno':
            return strtoupper(str_replace(' ', '', $v));
        case 'supervisor':
            return strtoupper($v);
        case 'external_organisation':
            return preg_replace('/\s+/u', ' ', $v);   // single spaces
    }
    return $v;
}

/**
 * Validate one field. $ctx: ['locations' => [id=>name], 'designations' => [...], 'roles' => [...], 'managers' => [id,...], 'self' => associate number]
 * Returns an error message or null.
 */
function hrms_validate_field($field, $v, array $ctx)
{
    $L = hrms_label($field);
    $len = fn($s) => mb_strlen((string)$s);
    $oneOf = fn($list) => in_array($v, $list, true) ? null : "$L: please choose a value from the list.";
    $date = function () use ($v, $L) {
        $d = DateTime::createFromFormat('Y-m-d', (string)$v);
        if (!$d || $d->format('Y-m-d') !== $v) return "$L must be a valid date.";
        if ($v < '1950-01-01' || $v > date('Y-m-d', strtotime('+2 years'))) return "$L is outside the allowed range.";
        return null;
    };
    $name = fn() => preg_match("/^\p{L}[\p{L} .'\-]{1,79}$/u", (string)$v) ? null : "$L should contain only letters, spaces, dots, apostrophes or hyphens (2-80 characters).";

    switch ($field) {
        case 'phone':
            if ($v === null) return "$L is required.";
            // no break
        case 'alt_phone':
        case 'emergency_contact1':
        case 'emergency_contact2':
            if ($v === null) return null;
            if (!preg_match('/^[6-9]\d{9}$/', $v)) return "$L must be a valid 10-digit mobile number (starting with 6, 7, 8 or 9).";
            if (preg_match('/^(\d)\1{9}$/', $v)) return "$L is not a valid number.";
            return null;
        case 'email':
            if ($v === null) return "$L is required.";
            // no break
        case 'alt_email':
            if ($v === null) return null;
            return ($len($v) <= 100 && filter_var($v, FILTER_VALIDATE_EMAIL)) ? null : "$L is not a valid email address.";
        case 'currentaddress':
        case 'permanentaddress':
            if ($v === null) return null;
            if ($len($v) < 10) return "$L looks too short. Please enter the full address.";
            return $len($v) <= 500 ? null : "$L must be at most 500 characters.";
        case 'panno':
            if ($v === null) return null;
            return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $v) ? null : "$L must look like ABCDE1234F (5 letters, 4 digits, 1 letter).";
        case 'father_name':
        case 'mother_name':
        case 'contact_person1':
        case 'contact_person2':
            return $v === null ? null : $name();
        case 'blood_group':
            return $v === null ? null : $oneOf(HRMS_BLOOD_GROUPS);
        case 'religion':
            return $v === null ? null : $oneOf(HRMS_RELIGIONS);
        case 'caste':
            return $v === null ? null : $oneOf(HRMS_CASTES);
        case 'eduq':
            return $v === null ? null : $oneOf(HRMS_EDUQ);
        case 'college_name':
            return ($v === null || ($len($v) >= 3 && $len($v) <= 150)) ? null : "$L must be 3-150 characters.";
        case 'enrollment_number':
            return ($v === null || preg_match('/^[A-Za-z0-9\/\-. ]{1,40}$/', $v)) ? null : "$L may contain only letters, digits, / - . (max 40).";
        case 'mjorsub':
            return ($v === null || ($len($v) >= 2 && $len($v) <= 100)) ? null : "$L must be 2-100 characters.";
        case 'workexperience':
            return ($v === null || $len($v) <= 2000) ? null : "$L must be at most 2000 characters.";
        case 'linkedin':
            if ($v === null) return null;
            return preg_match('#^https://([a-z]{2,3}\.)?linkedin\.com/[^\s<>"]{2,180}$#i', $v) ? null : "$L must be a linkedin.com profile link starting with https://";

            /* ---- Admin fields ---- */
        case 'doj':
            return $v === null ? "$L is required." : $date();
        case 'effectivedate':
            return $v === null ? null : $date();
        case 'basebranch':
            if ($v === null) return "$L is required.";
            // no break
        case 'depb':
            if ($v === null) return null;
            return (isset($ctx['locations'][(string)$v]) || in_array($v, $ctx['locations'], true)) ? null : "$L: please choose a location from the list.";
        case 'engagement':
            return $v === null ? "$L is required." : $oneOf(HRMS_ENGAGEMENTS);
        case 'job_type':
            return $v === null ? null : $oneOf(HRMS_JOB_TYPES);
        case 'class':
            return $v === null ? null : $oneOf(HRMS_WORK_MODES);
        case 'shift':
            return $v === null ? null : $oneOf(HRMS_SHIFTS);
        case 'project':
            return $v === null ? null : $oneOf(HRMS_PROJECTS);
        case 'filterstatus':
            return $v === null ? "$L is required." : $oneOf(HRMS_STATUSES);
        case 'position':
            return $v === null ? "$L is required." : $oneOf($ctx['designations'] ?? []);
        case 'role':
            return $v === null ? "$L is required." : $oneOf($ctx['roles'] ?? []);
        case 'supervisor':
            if ($v === null) return null;
            if ($v === ($ctx['self'] ?? '')) return "$L cannot be the associate themselves.";
            return in_array($v, $ctx['managers'] ?? [], true) ? null : "$L must be an active associate.";
        case 'salary':
            if ($v === null) return null;
            return (is_numeric($v) && (float)$v >= 0 && (float)$v <= 100000000) ? null : "$L must be a number between 0 and 10,00,00,000.";
        case 'remarks':
            return ($v === null || $len($v) <= 1000) ? null : "$L must be at most 1000 characters.";
        case 'scode':
            return ($v === null || preg_match('/^[A-Za-z0-9]{6,50}$/', $v)) ? null : "$L may contain only letters and digits (6-50).";
        case 'photo':
            return ($v === null || ($len($v) <= 500 && preg_match('#^https://[^\s<>"]+$#i', $v))) ? null : "$L must be an https:// link.";
        case 'absconding':
            return ($v === null || $v === 'Yes') ? null : "$L has an invalid value.";
        case 'external_organisation':
            if ($v === null) return null;   // required-ness is checked with the job type in hrms.php
            if ($len($v) < 2 || $len($v) > 200) return "$L must be 2-200 characters.";
            return preg_match('/[<>]/', $v) ? "$L cannot contain < or >." : null;
        case 'is_paid_membership':
        case 'mandatory_training_pending':
            return in_array($v, ['t', 'f'], true) ? null : "$L has an invalid value.";
    }
    return null;
}

/** Checks across fields (only for values being saved). $new = merged final values. */
function hrms_validate_pairs(array $new, array $changed)
{
    $err = [];
    $touched = fn(...$f) => (bool)array_intersect($f, $changed);
    if ($touched('alt_phone', 'phone') && !empty($new['alt_phone']) && $new['alt_phone'] === ($new['phone'] ?? null)) {
        $err[] = 'Telephone Number (Alt) must be different from your main number.';
    }
    if ($touched('alt_email', 'email') && !empty($new['alt_email']) && $new['alt_email'] === ($new['email'] ?? null)) {
        $err[] = 'Email Address (Alt) must be different from your main email.';
    }
    foreach ([1, 2] as $i) {
        if (!$touched("contact_person$i", "emergency_contact$i", 'phone')) continue;
        $p = $new["contact_person$i"] ?? null;
        $n = $new["emergency_contact$i"] ?? null;
        if ($p && !$n) $err[] = "Please enter Emergency Contact Number $i for $p.";
        if ($n && !$p) $err[] = "Please enter the name of Emergency Contact Person $i.";
        if ($n && $n === ($new['phone'] ?? null)) $err[] = "Emergency Contact Number $i cannot be your own number.";
    }
    if ($touched('emergency_contact1', 'emergency_contact2') && !empty($new['emergency_contact1']) && ($new['emergency_contact1'] === ($new['emergency_contact2'] ?? null))) {
        $err[] = 'The two emergency contact numbers are the same.';
    }
    if ($touched('effectivedate', 'doj') && !empty($new['effectivedate']) && !empty($new['doj']) && $new['effectivedate'] < $new['doj']) {
        $err[] = 'Last Working Day cannot be before the Date of Join.';
    }
    return $err;
}
