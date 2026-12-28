<?php
/*
 * Shared helpers for the asset pages: gps.php (register), scan-asset.php (verify), asset_verification_report.php,
 * gps_history.php and asset-management.php (hub).
 */
if (!function_exists('as_h')) {
    if (!defined('AS_VERIFY_DAYS')) define('AS_VERIFY_DAYS', 180);     // an asset should be checked at least every 6 months

    function as_h($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }

    function as_money($v): string
    {
        if ($v === null || $v === '') return '–';
        $v = (float)$v;
        return '₹' . number_format($v, abs($v - round($v)) > 0.004 ? 2 : 0);
    }

    function as_date($d, bool $time = false): string
    {
        return $d ? date($time ? 'd M Y, h:i A' : 'd M Y', strtotime((string)$d)) : '';
    }

    function as_cat_label($c): string
    {
        return ['fixed' => 'Fixed asset', 'consumable' => 'Consumable'][$c] ?? ($c ? ucfirst((string)$c) : '—');
    }

    // Thumbnail through the image proxy (Google Drive links), or null
    function as_thumb($url): ?string
    {
        if (!$url) return null;
        if (!function_exists('processImageUrl')) @include_once __DIR__ . '/../html/image_functions.php';
        return function_exists('processImageUrl') ? processImageUrl($url) : $url;
    }

    function as_is_pdf($url): bool
    {
        return $url && strtolower(pathinfo(parse_url((string)$url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)) === 'pdf';
    }

    // Verification: what a record means, in plain words
    function as_ver_label($status, $review = null): array
    {
        $s = (string)$status;
        if ($s === 'verified') return ['Verified', 'ok'];
        if ($s === 'file_uploaded') return ['Files added', 'info'];
        if ($s === 'pending_update') return ['Change requested', 'wait'];
        if (strpos($s, 'discrepancy_') === 0) return ['Issue: ' . as_issue_label(substr($s, 12)), 'bad'];
        return [$s !== '' ? ucfirst(str_replace('_', ' ', $s)) : 'Not verified', 'muted'];
    }

    function as_issue_label($t): string
    {
        return ['missing' => 'missing', 'damaged' => 'damaged', 'incorrect_info' => 'wrong details', 'wrong_location' => 'wrong place',
            'unauthorized_use' => 'unauthorised use', 'other' => 'other'][$t] ?? str_replace('_', ' ', (string)$t);
    }

    function as_review_label($review, $reviewedBy = null, $status = null): array
    {
        if ($status === 'verified' || ($review === 'approved' && $reviewedBy === 'system')) return ['No review needed', 'muted'];
        return ['approved' => ['Approved', 'ok'], 'rejected' => ['Rejected', 'bad'], 'pending' => ['Waiting for review', 'wait']][$review] ?? ['Waiting for review', 'wait'];
    }

    // Is a check due? $last = last verification date (or null)
    function as_due($last): array
    {
        if (!$last) return ['never', 'Never checked', 'bad'];
        $days = (int)floor((time() - strtotime((string)$last)) / 86400);
        if ($days > AS_VERIFY_DAYS) return ['overdue', 'Checked ' . as_ago($days) . ' – due', 'wait'];
        return ['ok', 'Checked ' . as_ago($days), 'ok'];
    }

    function as_ago(int $days): string
    {
        if ($days <= 0) return 'today';
        if ($days === 1) return 'yesterday';
        if ($days < 31) return $days . ' days ago';
        $m = (int)round($days / 30.4);
        if ($m < 12) return $m . ' month' . ($m === 1 ? '' : 's') . ' ago';
        $y = round($days / 365, 1);
        return rtrim(rtrim(number_format($y, 1), '0'), '.') . ' year' . ($y == 1 ? '' : 's') . ' ago';
    }

    // Words for gps_history change records
    function as_history_text(string $type, $changes): array
    {
        $c = is_array($changes) ? $changes : (json_decode((string)$changes, true) ?: []);
        $label = ['add_asset' => 'Added', 'edit' => 'Edited', 'bulk_update' => 'Bulk update', 'file_upload' => 'Files added', 'verification' => 'Verification', 'verification_update' => 'Updated after check'][$type] ?? ucfirst(str_replace('_', ' ', $type));
        $names = ['itemtype' => 'Type', 'itemname' => 'Name', 'quantity' => 'Quantity', 'remarks' => 'Remarks', 'collectedby' => 'Issued by', 'taggedto' => 'Tagged to',
            'tagged_to' => 'Tagged to', 'asset_status' => 'Status', 'status' => 'Status', 'asset_category' => 'Category', 'unit_cost' => 'Unit cost',
            'purchase_date' => 'Purchase date', 'location' => 'Location', 'asset_photo' => 'Photo', 'purchase_bill' => 'Bill'];
        $lines = [];
        foreach ($c as $k => $v) {
            $n = $names[$k] ?? ucfirst(str_replace('_', ' ', (string)$k));
            if ($k === 'asset_links' && is_array($v)) {
                if (!empty($v['added'])) $lines[] = 'Linked ' . implode(', ', (array)$v['added']);
                if (!empty($v['removed'])) $lines[] = 'Unlinked ' . implode(', ', (array)$v['removed']);
                continue;
            }
            if (in_array($k, ['asset_photo', 'purchase_bill'], true)) { $lines[] = $n . ' ' . ($v ? 'added' : 'removed'); continue; }
            if (is_array($v) && array_key_exists('to', $v)) { $lines[] = $n . ': ' . (($v['from'] ?? '') !== '' && $v['from'] !== null ? $v['from'] . ' → ' : '') . ($v['to'] === null || $v['to'] === '' ? 'none' : $v['to']); continue; }
            if (is_array($v)) $v = json_encode($v);
            if ($k === 'asset_category') $v = as_cat_label($v);
            if ($k === 'unit_cost' && $v !== '' && $v !== null) $v = as_money($v);
            $lines[] = $n . ': ' . ($v === '' || $v === null ? 'cleared' : $v);
        }
        return [$label, $lines];
    }
}
