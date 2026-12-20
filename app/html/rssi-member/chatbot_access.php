<?php
/**
 * Portal assistant: who may see and use it.
 * Settings are stored in chatbot_settings (changed on chatbot_settings.php). If that table is missing,
 * the 'rollout' value in chatbot_config.php is used.
 *
 *   mode    : off | admin | roles | all
 *   roles   : JSON list of role names (mode = roles). Admins are always included unless the mode is off.
 *   inactive: 1 = also show to Inactive accounts (they still only reach the pages Inactive users can open)
 */

function rcb_settings($refresh = false)
{
    global $con;
    static $s = null;
    if ($s !== null && !$refresh) return $s;
    $cfg = require __DIR__ . '/chatbot_config.php';
    $s = ['mode' => ($cfg['rollout'] ?? 'admin') === 'all' ? 'all' : 'admin', 'roles' => [], 'inactive' => true,
        'updated_by' => null, 'updated_on' => null, 'stored' => false];
    $r = @pg_query($con, "SELECT key, value, updated_by, updated_on FROM chatbot_settings");
    if ($r) {
        while ($row = pg_fetch_assoc($r)) {
            $s['stored'] = true;
            if ($row['key'] === 'mode' && in_array($row['value'], ['off', 'admin', 'roles', 'all'], true)) $s['mode'] = $row['value'];
            if ($row['key'] === 'roles') $s['roles'] = array_values(array_filter((array)json_decode($row['value'], true), 'is_string'));
            if ($row['key'] === 'inactive') $s['inactive'] = $row['value'] === '1';
            if (!$s['updated_on'] || $row['updated_on'] > $s['updated_on']) { $s['updated_on'] = $row['updated_on']; $s['updated_by'] = $row['updated_by']; }
        }
    }
    return $s;
}

/** Is the assistant switched on for this user? (Used by the chat button and the API.) */
function rcb_assistant_enabled($role, $filterstatus)
{
    $s = rcb_settings();
    if ($s['mode'] === 'off') return false;
    $isAdmin = $role === 'Admin' && $filterstatus === 'Active';
    if ($isAdmin) return true;
    if ($filterstatus !== 'Active' && !$s['inactive']) return false;
    if ($s['mode'] === 'all') return true;
    if ($s['mode'] === 'roles') return in_array((string)$role, $s['roles'], true);
    return false;   // admin only
}

function rcb_save_setting($key, $value, $by)
{
    global $con;
    return pg_query_params($con, "INSERT INTO chatbot_settings (key, value, updated_by, updated_on) VALUES ($1, $2, $3, NOW())
        ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_on = NOW()", [$key, $value, $by]);
}
