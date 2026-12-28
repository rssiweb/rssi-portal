<?php
/*
 * What is mandatory – documents and interview scores – set on rssi-member/interview_requirements.php
 * and kept in requirement_settings (migrations/requirement_settings.sql). Until that page is saved,
 * rq_defaults() applies: exactly the rules the portal used before the page existed.
 *
 *   Documents a person must give = documents for their qualification + documents for their type of association,
 *   with a separate list for applicants (TAP) and for members after joining (document archive).
 *   Interview scores that must be filled in = by type of association, for the technical and the HR interview.
 *
 * Used by: tap/document_verification.php (util/tap_journey.php), rssi-member/digital_archive.php and archive_approval.php
 * (doc_archive_util.php), tap_doc_approval.php, technical_interview.php, hr_interview.php and util/applicant_docs.php.
 */
if (!function_exists('rq_rules')) {

    /** Qualifications people choose (application form and profile), lowest first. */
    function rq_qualifications(): array
    {
        return ['Class 12th Pass', 'Bachelor Degree Regular', 'Bachelor Degree Correspondence', 'Master Degree',
            'PhD (Doctorate Degree)', 'Post Doctorate or 5 years experience', 'Culture, Art & Sports etc.'];
    }

    /** Education documents, in level order (the "same as level" shortcut ticks everything up to one). */
    function rq_edu_docs(): array
    {
        return ['highschool' => '10th marksheet', 'intermediate' => '12th marksheet', 'graduation' => 'Graduation marksheet', 'post_graduation' => 'Post-graduation marksheet'];
    }

    /** Other documents that can be made mandatory by type of association. */
    function rq_other_docs(): array
    {
        return ['aadhar_card' => 'Aadhaar card', 'pan_card' => 'PAN card', 'offer_letter' => 'Offer letter (signed)',
            'previous_employment_information' => 'Previous employment', 'additional_certificate' => 'Training or course certificate'];
    }

    /** Types of association; applicants say "Membership", members say "Member" – both are the same type here. */
    function rq_types(): array
    {
        return ['Employee' => 'Employee', 'Volunteer' => 'Volunteer', 'Intern' => 'Intern', 'Member' => 'Member'];
    }

    function rq_type_key(?string $t): string
    {
        $t = trim((string)$t);
        if (strcasecmp($t, 'Membership') === 0) return 'Member';
        foreach (rq_types() as $k => $_) if (strcasecmp($t, $k) === 0) return $k;
        return $t;
    }

    function rq_tech_fields(): array
    {
        return ['subjectKnowledge' => 'Subject knowledge', 'computerKnowledge' => 'Computer knowledge', 'demoClass' => 'Demo class performance', 'writtenTest' => 'Written test (RTET)'];
    }

    function rq_hr_fields(): array
    {
        return ['adaptability' => 'Adaptability', 'clarity_of_thoughts' => 'Clarity of thoughts', 'educational_orientation' => 'Educational sector orientation',
            'communication' => 'Communication', 'cultural_fit' => 'Cultural fit', 'personality_bearing' => 'Personality / bearing'];
    }

    /** The old rule: a word in the qualification decides the marksheets. Used for the defaults and for qualifications not in the list. */
    function rq_legacy_edu(string $q): array
    {
        $map = [
            '11' => ['highschool'],
            '12' => ['highschool', 'intermediate'],
            'Bachelor' => ['highschool', 'intermediate', 'graduation'],
            'Master' => ['highschool', 'intermediate', 'graduation', 'post_graduation'],
            'Doctorate' => ['highschool', 'intermediate', 'graduation', 'post_graduation'],
        ];
        foreach ($map as $word => $docs) if ($q !== '' && stripos($q, $word) !== false) return $docs;
        return [];
    }

    /** The rules before this page existed. */
    function rq_defaults(): array
    {
        $qual = [];
        foreach (rq_qualifications() as $q) $qual[$q] = rq_legacy_edu($q);
        $app = $mem = $tech = $hr = [];
        foreach (rq_types() as $k => $_) {
            $app[$k] = ['aadhar_card'];
            $mem[$k] = ['aadhar_card', 'pan_card', 'offer_letter'];
            $tech[$k] = $k === 'Employee' ? ['subjectKnowledge', 'computerKnowledge', 'demoClass'] : [];
            $hr[$k] = $k === 'Employee' ? array_keys(rq_hr_fields()) : [];
        }
        return ['qual' => $qual, 'applicant_docs' => $app, 'member_docs' => $mem, 'tech' => $tech, 'hr' => $hr];
    }

    function rq_ready($con): bool
    {
        static $ok = null;
        if ($ok === null) {
            $r = @pg_query($con, "SELECT to_regclass('requirement_settings') IS NOT NULL");
            $ok = $r && pg_fetch_result($r, 0, 0) === 't';
        }
        return $ok;
    }

    /** The rules in force: saved ones over the defaults (a part never saved keeps its default). */
    function rq_rules($con): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $rules = rq_defaults();
        if ($con && rq_ready($con)) {
            $r = @pg_query($con, "SELECT rules FROM requirement_settings WHERE id = 1");
            $saved = ($r && pg_num_rows($r)) ? json_decode((string)pg_fetch_result($r, 0, 0), true) : null;
            if (is_array($saved)) {
                foreach ($rules as $part => $v) {
                    if (isset($saved[$part]) && is_array($saved[$part])) $rules[$part] = array_merge($v, $saved[$part]);
                }
            }
        }
        return $cache = $rules;
    }

    /** Education documents for a qualification: the exact row on the page, else the old word rule. */
    function rq_docs_for_qualification($con, ?string $qualification): array
    {
        $q = trim((string)$qualification);
        $rules = rq_rules($con);
        if ($q !== '' && array_key_exists($q, $rules['qual'])) return array_values($rules['qual'][$q]);
        return rq_legacy_edu($q);
    }

    /** Documents an applicant must upload in TAP. */
    function rq_applicant_docs($con, ?string $qualification, ?string $type): array
    {
        $rules = rq_rules($con);
        $t = rq_type_key($type);
        $extra = $rules['applicant_docs'][$t] ?? ($rules['applicant_docs']['Employee'] ?? []);
        return array_values(array_unique(array_merge($extra, rq_docs_for_qualification($con, $qualification))));
    }

    /** Documents a member must keep in their document archive. */
    function rq_member_docs($con, ?string $qualification, ?string $type): array
    {
        $rules = rq_rules($con);
        $t = rq_type_key($type);
        $extra = $rules['member_docs'][$t] ?? ($rules['member_docs']['Employee'] ?? []);
        return array_values(array_unique(array_merge($extra, rq_docs_for_qualification($con, $qualification))));
    }

    /** Interview scores that must be filled in ('tech' or 'hr') for a type of association. */
    function rq_required_scores($con, string $stage, ?string $type): array
    {
        $rules = rq_rules($con);
        return array_values($rules[$stage][rq_type_key($type)] ?? []);
    }
}
