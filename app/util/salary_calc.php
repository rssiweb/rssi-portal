<?php
/**
 * Salary calculator – % of monthly gross (same method as the HR Excel sheet).
 *
 * You enter the monthly gross ("Actual Monthly", e.g. ₹12,000). Each component has a rule:
 *   pct         – % of monthly gross              (Basic 45%, HRA 23%, Travel 5%, Variable 21%, APP 6%)
 *   fixed_month – fixed ₹ every month
 *   fixed_year  – fixed ₹ per year                (Gems ₹3,000, Diwali gift ₹700)
 *   leave       – (Basic ÷ 30) × leave days a year (18 days)
 * "In payslip" decides whether the item is paid every month (it gets a monthly amount and
 * payroll picks it up) or is only part of CTC (monthly amount left empty – payroll skips it).
 *
 * EPF / ESI (switch):
 *   Employee EPF = EPF% of Basic            – deducted in the payslip
 *   Employee ESI = ESI% of monthly pay      – deducted in the payslip (pay = items in payslip)
 *   Employer EPF / ESI                      – part of CTC, not in the payslip
 *
 * CTC per year = everything monthly × 12 + yearly items + employer EPF/ESI × 12.
 * Amounts are whole rupees. Rounding left over from the % split goes to HRA, so the % items
 * always add up exactly to the monthly gross.
 */

const SC_RULES = ['pct', 'fixed_month', 'fixed_year', 'leave'];

/** The starting template, taken from the HR sheet (NEW_EE_FT). */
function sc_default_config(): array
{
    return [
        'version' => 1,
        'rows' => [
            ['key' => 'basic',  'name' => 'Basic Salary',             'type_id' => 1, 'rule' => 'pct',        'value' => 45,   'payslip' => true],
            ['key' => 'hra',    'name' => 'House Rent Allowance',     'type_id' => 1, 'rule' => 'pct',        'value' => 23,   'payslip' => true],
            ['key' => 'travel', 'name' => 'Conveyance Allowance',     'type_id' => 1, 'rule' => 'pct',        'value' => 5,    'payslip' => true],
            ['key' => 'var',    'name' => 'Variable Pay',             'type_id' => 2, 'rule' => 'pct',        'value' => 21,   'payslip' => true],
            ['key' => 'app',    'name' => 'Annual Performance Pay',   'type_id' => 2, 'rule' => 'pct',        'value' => 6,    'payslip' => false],
            ['key' => 'gems',   'name' => 'Gems',                     'type_id' => 2, 'rule' => 'fixed_year', 'value' => 3000, 'payslip' => false],
            ['key' => 'leave',  'name' => 'Leaves',                   'type_id' => 3, 'rule' => 'leave',      'value' => 18,   'payslip' => false],
            ['key' => 'diwali', 'name' => 'Diwali Gift',              'type_id' => 3, 'rule' => 'fixed_year', 'value' => 700,  'payslip' => false],
            ['key' => 'comm',   'name' => 'Communication Allowance',  'type_id' => 3, 'rule' => 'fixed_year', 'value' => 0,    'payslip' => false],
        ],
        'epf' => ['on' => false, 'emp' => 12, 'er' => 12],
        'esi' => ['on' => false, 'emp' => 0.75, 'er' => 3.25],
    ];
}

/** Clean up a config that came from the browser or the database. */
function sc_clean_config($cfg): array
{
    if (is_string($cfg)) $cfg = json_decode($cfg, true);
    if (!is_array($cfg)) return sc_default_config();
    $out = ['version' => 1, 'rows' => []];
    foreach (($cfg['rows'] ?? []) as $r) {
        $name = trim((string)($r['name'] ?? ''));
        $rule = in_array($r['rule'] ?? '', SC_RULES, true) ? $r['rule'] : 'fixed_month';
        if ($name === '') continue;
        $out['rows'][] = [
            'key' => preg_replace('/[^a-z0-9_]/', '', strtolower((string)($r['key'] ?? ''))) ?: 'c' . count($out['rows']),
            'name' => mb_substr($name, 0, 80),
            'master_id' => isset($r['master_id']) && $r['master_id'] !== '' ? (int)$r['master_id'] : null,
            'type_id' => (int)($r['type_id'] ?? 1) ?: 1,
            'rule' => $rule,
            'value' => max(0, round((float)($r['value'] ?? 0), 2)),
            // yearly and leave items are never paid monthly
            'payslip' => in_array($rule, ['fixed_year', 'leave'], true) ? false : !empty($r['payslip']),
            'deduct' => !empty($r['deduct']),
        ];
        // a deduction is a fixed monthly amount taken off in the payslip
        $last = count($out['rows']) - 1;
        if ($out['rows'][$last]['deduct']) { $out['rows'][$last]['rule'] = 'fixed_month'; $out['rows'][$last]['payslip'] = true; }
    }
    foreach (['epf' => [12, 12], 'esi' => [0.75, 3.25]] as $k => [$e, $r]) {
        $out[$k] = [
            'on' => !empty($cfg[$k]['on']),
            'emp' => max(0, min(100, (float)($cfg[$k]['emp'] ?? $e))),
            'er' => max(0, min(100, (float)($cfg[$k]['er'] ?? $r))),
        ];
    }
    return $out;
}

/**
 * Work out every amount. Returns lines (monthly / annual per item) and totals.
 */
function sc_calculate(array $cfg, float $gross): array
{
    $cfg = sc_clean_config($cfg);
    $gross = max(0, round($gross));
    $lines = [];
    $pctSum = 0.0;
    $pctIdx = [];
    foreach ($cfg['rows'] as $i => $r) {
        $m = null; $a = 0.0;
        if ($r['rule'] === 'pct') {
            $pctSum += $r['value'];
            $m = round($gross * $r['value'] / 100);
            $pctIdx[] = $i;
        } elseif ($r['rule'] === 'fixed_month') {
            $m = round($r['value']);
        }
        $lines[$i] = $r + ['monthly' => $m, 'annual' => $a, 'is_deduction' => $r['deduct']];
    }
    // rounding: % items must add up to exactly gross × total%
    if ($pctIdx) {
        $target = round($gross * $pctSum / 100);
        $got = array_sum(array_map(fn($i) => $lines[$i]['monthly'], $pctIdx));
        if ($got != $target) {
            $adj = null;
            foreach ($pctIdx as $i) if ($lines[$i]['key'] === 'hra') $adj = $i;
            $adj = $adj ?? end($pctIdx);
            $lines[$adj]['monthly'] += $target - $got;
        }
    }
    $basic = 0.0;
    foreach ($lines as $l) if ($l['key'] === 'basic' || stripos($l['name'], 'basic') === 0) { $basic = (float)$l['monthly']; break; }
    foreach ($lines as $i => $l) {
        if ($l['rule'] === 'fixed_year') $lines[$i]['annual'] = round($l['value']);
        elseif ($l['rule'] === 'leave') $lines[$i]['annual'] = round($basic / 30 * $l['value']);
        else $lines[$i]['annual'] = $l['monthly'] * 12;
    }
    // what the payslip pays every month (before deductions)
    $payslipEarn = 0.0;
    foreach ($lines as $l) if ($l['payslip'] && !$l['is_deduction'] && $l['monthly'] !== null) $payslipEarn += $l['monthly'];

    $stat = [];
    if ($cfg['epf']['on']) {
        $e = ceil($basic * $cfg['epf']['emp'] / 100);
        $r = ceil($basic * $cfg['epf']['er'] / 100);
        $stat[] = ['key' => 'epf_emp', 'name' => 'EPF - Employee', 'type_id' => 4, 'rule' => 'auto', 'value' => $cfg['epf']['emp'], 'payslip' => true, 'monthly' => $e, 'annual' => $e * 12, 'is_deduction' => true];
        $stat[] = ['key' => 'epf_er', 'name' => 'EPF - Employer', 'type_id' => 3, 'rule' => 'auto', 'value' => $cfg['epf']['er'], 'payslip' => false, 'monthly' => $r, 'annual' => $r * 12, 'is_deduction' => false];
    }
    if ($cfg['esi']['on']) {
        $e = ceil($payslipEarn * $cfg['esi']['emp'] / 100);
        $r = ceil($payslipEarn * $cfg['esi']['er'] / 100);
        $stat[] = ['key' => 'esi_emp', 'name' => 'ESI - Employee', 'type_id' => 4, 'rule' => 'auto', 'value' => $cfg['esi']['emp'], 'payslip' => true, 'monthly' => $e, 'annual' => $e * 12, 'is_deduction' => true];
        $stat[] = ['key' => 'esi_er', 'name' => 'ESI - Employer', 'type_id' => 3, 'rule' => 'auto', 'value' => $cfg['esi']['er'], 'payslip' => false, 'monthly' => $r, 'annual' => $r * 12, 'is_deduction' => false];
    }
    foreach ($stat as &$x) $x['deduct'] = $x['is_deduction'];
    unset($x);
    $lines = array_merge(array_values($lines), $stat);

    // monthly gross = everything earned per month (the % items add up to the base you typed)
    $grossMonthly = 0.0;
    foreach ($lines as $l) if (!$l['is_deduction'] && $l['rule'] !== 'auto' && $l['monthly'] !== null) $grossMonthly += $l['monthly'];
    $t = ['pct_total' => round($pctSum, 2), 'base' => $gross, 'has_pct' => (bool)$pctIdx, 'gross_monthly' => $grossMonthly, 'payslip_earnings' => 0, 'deductions' => 0,
          'in_hand' => 0, 'not_monthly' => 0, 'ctc_annual' => 0, 'employer' => 0, 'basic' => $basic];
    foreach ($lines as $l) {
        if ($l['is_deduction']) { $t['deductions'] += $l['monthly']; continue; }   // part of gross already
        $t['ctc_annual'] += $l['annual'];
        if ($l['payslip']) $t['payslip_earnings'] += $l['monthly'];
        elseif (in_array($l['key'], ['epf_er', 'esi_er'], true)) $t['employer'] += $l['annual'];
        else $t['not_monthly'] += $l['annual'];
    }
    $t['in_hand'] = $t['payslip_earnings'] - $t['deductions'];
    $t['ctc_monthly'] = round($t['ctc_annual'] / 12);
    return ['config' => $cfg, 'lines' => $lines, 'totals' => $t];
}
