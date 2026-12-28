<?php
/*
 * An applicant's documents as Document verification (tap_doc_approval.php) records them in `archive`:
 * the ones their qualification needs plus anything else they uploaded, each Verified or not.
 * Only the required ones are counted and raise alerts; anything else uploaded is listed as 'extras'.
 * Read live – change a document's status on Document verification and every page follows.
 * Used by technical_interview.php, hr_interview.php and applicant_profile.php.
 */
if (!function_exists('ad_status')) {

    function ad_labels(): array
    {
        return [
            'highschool' => 'Highschool marksheet',
            'intermediate' => 'Intermediate marksheet',
            'graduation' => 'Graduation marksheet',
            'post_graduation' => 'Post-graduation marksheet',
            'additional_certificate' => 'Additional training or course certificate',
            'previous_employment_information' => 'Previous employment information',
            'pan_card' => 'PAN card',
            'offer_letter' => 'Offer letter (signed)',
            'aadhar_card' => 'Aadhaar card',
        ];
    }

    require_once __DIR__ . '/requirements_util.php';   // what is mandatory: Interview requirements

    /**
     * ['items' => [file => ['label', 'ok' => bool, 'word' => 'Verified' | 'Rejected' | 'Awaiting review' | 'Not uploaded']],
     *  'gaps' => [file => 'Aadhaar card (rejected)', …], 'verified' => n, 'total' => n]
     */
    function ad_status($con, string $applicationNumber, string $qualification, ?string $type = null): array
    {
        $uploaded = [];
        $r = pg_query_params($con, "SELECT DISTINCT ON (file_name) file_name, verification_status
                                    FROM archive WHERE uploaded_by = $1
                                    ORDER BY file_name, uploaded_on DESC, doc_id DESC", [$applicationNumber]);
        while ($r && ($f = pg_fetch_assoc($r))) $uploaded[$f['file_name']] = (string)$f['verification_status'];

        // 'items' = the required documents (counted, and the only ones that raise alerts); 'extras' = anything else uploaded
        $labels = ad_labels();
        $required = rq_applicant_docs($con, $qualification, $type);
        $out = ['items' => [], 'extras' => [], 'gaps' => [], 'verified' => 0, 'total' => 0];
        foreach (array_values(array_unique(array_merge($required, array_keys($uploaded)))) as $name) {
            $s = $uploaded[$name] ?? null;
            $word = $s === null ? 'Not uploaded' : ($s === 'Verified' ? 'Verified' : ($s === 'Rejected' ? 'Rejected' : 'Awaiting review'));
            $label = $labels[$name] ?? ucwords(str_replace('_', ' ', $name));
            $ok = $word === 'Verified';
            if (!in_array($name, $required, true)) {
                $out['extras'][$name] = ['label' => $label, 'ok' => $ok, 'word' => $word];
                continue;
            }
            $out['items'][$name] = ['label' => $label, 'ok' => $ok, 'word' => $word];
            $out['total']++;
            if ($ok) $out['verified']++;
            else $out['gaps'][$name] = $label . ' (' . strtolower($word) . ')';
        }
        return $out;
    }
}
