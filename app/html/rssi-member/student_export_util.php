<?php
/**
 * Student export field catalogue (tables student_export_fields + student_export_field_roles,
 * migrations/student_export_fields.sql). Admin manages it on student_export_settings.php.
 * Used by student.php (export window), student_export.php (the CSV) and student_export_settings.php.
 */
if (!function_exists('sef_fields')) {

    /** Calculated fields: key => description (shown on the settings page) */
    function sef_computed(): array
    {
        return [
            'age'           => 'Age in years, from the date of birth',
            'location_name' => 'Branch name (from the branch id)',
            'aadhaar_doc'   => 'Yes / No: student Aadhaar card uploaded',
            'caste_doc'     => 'Yes / No: caste document uploaded',
            'form_1a'       => 'Yes / No: Form 1A submitted',
            'form_1b'       => 'Yes / No: Form 1B submitted (blank for LG1 and school-going students)',
        ];
    }

    /** Columns of rssimyprofile_student (for adding new fields) */
    function sef_student_columns($con): array
    {
        $r = @pg_query($con, "SELECT column_name FROM information_schema.columns WHERE table_name = 'rssimyprofile_student' ORDER BY column_name");
        return $r ? array_column(pg_fetch_all($r) ?: [], 'column_name') : [];
    }

    /** All fields with their role settings: [id => field + 'roles' => [role => ['export' => bool, 'masked' => bool]]] */
    function sef_fields($con, bool $activeOnly = false): array
    {
        $out = [];
        $r = @pg_query($con, "SELECT * FROM student_export_fields" . ($activeOnly ? " WHERE active" : "") . " ORDER BY sort_order, id");
        if (!$r) return $out;
        while ($f = pg_fetch_assoc($r)) {
            $f['active'] = $f['active'] === 't';
            $f['roles'] = [];
            $out[(int)$f['id']] = $f;
        }
        if ($out) {
            $rr = @pg_query($con, "SELECT field_id, role_name, can_export, masked FROM student_export_field_roles");
            if ($rr) while ($x = pg_fetch_assoc($rr)) {
                if (isset($out[(int)$x['field_id']])) {
                    $out[(int)$x['field_id']]['roles'][$x['role_name']] = ['export' => $x['can_export'] === 't', 'masked' => $x['masked'] === 't'];
                }
            }
        }
        return $out;
    }

    /** Fields this role may export (active only), in order: [field_key => ['label','group','masked','source']] */
    function sef_allowed($con, string $role): array
    {
        $out = [];
        foreach (sef_fields($con, true) as $f) {
            $rs = $f['roles'][$role] ?? null;
            if (!$rs || !$rs['export']) continue;
            if ($f['source'] === 'computed' && !isset(sef_computed()[$f['field_key']])) continue;
            $out[$f['field_key']] = ['label' => $f['label'], 'group' => $f['group_name'], 'masked' => $rs['masked'], 'source' => $f['source']];
        }
        return $out;
    }

    /** Keep only the last 4 characters: XXXXXXXX1234 (blank stays blank) */
    function sef_mask($value): string
    {
        $value = trim((string)$value);
        if ($value === '') return '';
        if (mb_strlen($value) <= 4) return str_repeat('X', mb_strlen($value));
        return str_repeat('X', mb_strlen($value) - 4) . mb_substr($value, -4);
    }
}
