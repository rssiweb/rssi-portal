<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
  $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
  header("Location: index.php");
  exit;
}

validation();

// Set headers first
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Get date range from request
$start = $_GET['start'] ?? date('Y-m-01');
$end   = $_GET['end']   ?? date('Y-m-t');

// Admins see everything; others are scoped to their department
$isAdmin = (($role ?? '') === 'Admin');

$userDepb = null;
if (!$isAdmin && !empty($associatenumber)) {
    $depbRes = pg_query_params(
        $con,
        "SELECT depb FROM rssimyaccount_members WHERE associatenumber = \$1",
        [$associatenumber]
    );
    if ($depbRes) {
        $depbRow = pg_fetch_assoc($depbRes);
        if ($depbRow && $depbRow['depb'] !== null && $depbRow['depb'] !== '') {
            $userDepb = (int)$depbRow['depb'];
        }
    }
}

$response = [
    'holiday_dates' => [],
    'event_dates'   => [],
    'holidays'      => [],   // [{date, name}] for the "coming up" list
    'events'        => [],   // [{date, name, type}]
    'user_depb'     => $userDepb,
    'error'         => null
];

try {
    // Validate date format
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        throw new Exception('Invalid date format. Use YYYY-MM-DD');
    }

    // ---------- HOLIDAYS ----------
    if ($isAdmin) {
        // Admin: no location filter at all
        $holidaySql = "
            SELECT DISTINCT holiday_date::date AS date, holiday_name AS name
            FROM holidays
            WHERE holiday_date BETWEEN \$1 AND \$2
            ORDER BY 1, 2";
        $holidayResult = pg_query_params($con, $holidaySql, [$start, $end]);
    } elseif ($userDepb !== null) {
        $holidaySql = "
            SELECT DISTINCT holiday_date::date AS date, holiday_name AS name
            FROM holidays
            WHERE holiday_date BETWEEN \$1 AND \$2
              AND (location IS NULL OR location = \$3)
            ORDER BY 1, 2";
        $holidayResult = pg_query_params($con, $holidaySql, [$start, $end, $userDepb]);
    } else {
        $holidaySql = "
            SELECT DISTINCT holiday_date::date AS date, holiday_name AS name
            FROM holidays
            WHERE holiday_date BETWEEN \$1 AND \$2
              AND location IS NULL
            ORDER BY 1, 2";
        $holidayResult = pg_query_params($con, $holidaySql, [$start, $end]);
    }

    if ($holidayResult) {
        while ($row = pg_fetch_assoc($holidayResult)) {
            if (!in_array($row['date'], $response['holiday_dates'], true)) $response['holiday_dates'][] = $row['date'];
            $response['holidays'][] = ['date' => $row['date'], 'name' => $row['name']];
        }
    }

    // ---------- EVENTS ----------
    if ($isAdmin) {
        $eventSql = "
            SELECT DISTINCT e.event_date::date AS date, e.event_name AS name, COALESCE(et.display_name, 'Event') AS type
            FROM internal_events e
            LEFT JOIN event_types et ON et.id = e.event_type
            WHERE e.event_date BETWEEN \$1 AND \$2
            ORDER BY 1, 2";
        $eventResult = pg_query_params($con, $eventSql, [$start, $end]);
    } elseif ($userDepb !== null) {
        $eventSql = "
            SELECT DISTINCT e.event_date::date AS date, e.event_name AS name, COALESCE(et.display_name, 'Event') AS type
            FROM internal_events e
            LEFT JOIN event_types et ON et.id = e.event_type
            WHERE e.event_date BETWEEN \$1 AND \$2
              AND (e.location IS NULL OR e.location = \$3)
            ORDER BY 1, 2";
        $eventResult = pg_query_params($con, $eventSql, [$start, $end, $userDepb]);
    } else {
        $eventSql = "
            SELECT DISTINCT e.event_date::date AS date, e.event_name AS name, COALESCE(et.display_name, 'Event') AS type
            FROM internal_events e
            LEFT JOIN event_types et ON et.id = e.event_type
            WHERE e.event_date BETWEEN \$1 AND \$2
              AND e.location IS NULL
            ORDER BY 1, 2";
        $eventResult = pg_query_params($con, $eventSql, [$start, $end]);
    }

    if ($eventResult) {
        while ($row = pg_fetch_assoc($eventResult)) {
            if (!in_array($row['date'], $response['event_dates'], true)) $response['event_dates'][] = $row['date'];
            $response['events'][] = ['date' => $row['date'], 'name' => $row['name'], 'type' => $row['type']];
        }
    }

    // Metadata
    $response['meta'] = [
        'date_range'    => ['start' => $start, 'end' => $end],
        'holiday_count' => count($response['holiday_dates']),
        'event_count'   => count($response['event_dates']),
        'timestamp'     => date('c')
    ];
} catch (Exception $e) {
    $response['error'] = $e->getMessage();
    http_response_code(400);
}

echo json_encode($response);
exit;
