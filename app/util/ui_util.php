<?php
/*
 * Shared look for the redesigned rssi-member pages (worklists, schedule hub, fees, apps …):
 *   ui_nav($group, $current)  links bar between pages of one group, only pages the person can open
 *   ui_css()                  common card / table / tabs / side-panel styles (on top of rssi-modern.css)
 */
if (!function_exists('ui_nav')) {
    function ui_groups(): array
    {
        return [
            'worklist' => [['hrms_worklist.php', 'bi-person-lines-fill', 'HRMS'], ['post_worklist.php', 'bi-megaphone', 'Posts'], ['iexplore_worklist.php', 'bi-mortarboard', 'iExplore']],
            'schedule' => [
                ['shift_planner.php', 'bi-calendar-plus', 'Shift planner'], ['view_shift.php', 'bi-calendar-week', 'View shifts'], ['closure_assign.php', 'bi-door-closed', 'Closing duty'],
                ['student_class_days.php', 'bi-journal-check', 'Class days'], ['class_days_exception.php', 'bi-calendar-x', 'Class day exceptions'],
                ['workday_exceptions.php', 'bi-briefcase', 'Workday exceptions'], ['holiday_management.php', 'bi-balloon', 'Holidays'],
            ],
            'fees' => [['fee_structure_management.php', 'bi-cash-stack', 'Fee structure'], ['fee_lock_management.php', 'bi-lock', 'Fee lock']],
            'apps' => [['app_store.php', 'bi-grid-3x3-gap', 'App store'], ['app_management.php', 'bi-sliders', 'Manage apps']],
            'survey' => [['survey_view.php', 'bi-clipboard-data', 'Survey results'], ['appointments.php', 'bi-calendar-event', 'Appointments']],
        ];
    }

    function ui_nav(string $group, string $current): string
    {
        $links = ui_groups()[$group] ?? [];
        if (class_exists('MenuConfig')) $links = array_values(array_filter($links, fn($l) => $l[0] === $current || MenuConfig::canAccessPage($l[0])));
        if (count($links) < 2) return '';
        $out = '<nav class="ui-nav">';
        foreach ($links as [$p, $i, $t]) $out .= '<a href="' . $p . '"' . ($p === $current ? ' class="on"' : '') . '><i class="bi ' . $i . '"></i> ' . $t . '</a>';
        return $out . '</nav>';
    }

    function ui_css(): string
    {
        return <<<CSS
        <style>
            .ui-nav { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
            .ui-nav a { padding: 6px 12px; border-radius: 999px; border: 1px solid var(--rm-line); background: #fff; color: #3c4b6b; font-size: .82rem; font-weight: 600; text-decoration: none; white-space: nowrap; }
            .ui-nav a:hover { border-color: #b9c8ee; }
            .ui-nav a.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
            .ui-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
            .ui-pad { padding: 16px; }
            .ui-sub { font-size: .78rem; color: var(--rm-sub); }
            .ui-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
            .ui-head h6 { margin: 0; font-weight: 700; }
            .ui-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
            .ui-bar .form-label, .ui-card .form-label, .offcanvas .form-label { font-size: .76rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
            .ui-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--rm-line); padding: 0 12px; overflow-x: auto; }
            .ui-tabs > a, .ui-tabs > button { background: none; border: 0; padding: 11px 12px; color: var(--rm-sub); text-decoration: none; border-bottom: 2px solid transparent; white-space: nowrap; font-weight: 600; font-size: .88rem; }
            .ui-tabs > .on { color: var(--rm-brand); border-color: var(--rm-brand); }
            .ui-tabs .cnt { display: inline-block; min-width: 20px; padding: 0 6px; border-radius: 999px; background: #eef1f5; font-size: .72rem; margin-left: 4px; text-align: center; }
            .ui-tabs .on .cnt { background: var(--rm-brand-soft); }
            table.ui-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
            table.ui-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 12px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
            table.ui-t td { padding: 9px 12px; border-bottom: 1px solid #eef1f5; vertical-align: middle; }
            table.ui-t tr:last-child td { border-bottom: 0; }
            table.ui-t tr:hover td { background: #fafcff; }
            table.ui-t td.num, table.ui-t th.num { text-align: right; font-variant-numeric: tabular-nums; }
            .ui-grid { display: grid; grid-template-columns: minmax(0, 1fr) 400px; gap: 16px; align-items: start; }
            @media (max-width: 1199px) { .ui-grid { grid-template-columns: 1fr; } }
            .ui-av { width: 36px; height: 36px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; flex: none; overflow: hidden; position: relative; font-size: .9rem; }
            .ui-av img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
            .ui-who { display: flex; gap: 10px; align-items: center; min-width: 0; }
            .ui-old { color: #8a94a6; text-decoration: line-through; }
            .ui-new { color: #146c2e; font-weight: 600; }
            .ui-sel { position: sticky; bottom: 12px; z-index: 5; display: none; align-items: center; gap: 10px; margin: 12px; padding: 10px 14px; border-radius: 14px; background: #1f2d4d; color: #fff; box-shadow: 0 8px 24px rgba(20, 30, 60, .25); }
            .ui-sel.show { display: flex; }
            .ui-sel .btn-light { background: #fff; }
            .offcanvas.ui-side { width: 520px; max-width: 100%; }
            .ui-dl { display: grid; grid-template-columns: 130px 1fr; gap: 6px 12px; font-size: .88rem; margin: 0; }
            .ui-dl dt { color: var(--rm-sub); font-weight: 600; font-size: .78rem; padding-top: 2px; }
            .ui-dl dd { margin: 0; word-break: break-word; }
            .ui-sec { font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; margin: 16px 0 8px; }
            .ui-card .select2-container, .offcanvas .select2-container { width: 100% !important; }
        </style>
        CSS;
    }
}
