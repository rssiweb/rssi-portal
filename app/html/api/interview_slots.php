<?php
/**
 * Open interview slots for the slot picker (rssi.in/signup and the applicant portal).
 * GET ?branch=ID -> { success, picks, notice_hours, slots: [{ id, start, end }] }   (start/end: "YYYY-MM-DD HH:MM", India time)
 * Slots are set by the admin on rssi-member/interview_slots.php.
 */
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/../../util/interview_slots_util.php";
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$branch = isset($_GET['branch']) && $_GET['branch'] !== '' ? (int)$_GET['branch'] : null;
$slots = array_map(fn($s) => [
    'id'    => (int)$s['id'],
    'start' => date('Y-m-d H:i', strtotime($s['slot_start'])),
    'end'   => date('Y-m-d H:i', strtotime($s['slot_end'])),
], isl_open_slots($con, $branch));

echo json_encode([
    'success' => isl_ready($con),
    'picks' => ISL_PICKS,
    'notice_hours' => ISL_MIN_NOTICE_HOURS,
    'slots' => $slots,
]);
