<?php
/*
 * Shared bits for the stock pages (stock_add, stock_out, stock_in, items, prices, units, groups, insights):
 * the links bar between them, the "in stock" calculation and the common styles.
 */
if (!function_exists('st_nav')) {
    // Links bar: only pages the person can open (Access Panel) are shown.
    function st_nav(string $current): string
    {
        $links = [
            ['stock_management.php', 'bi-grid', 'Overview'], ['stock_add.php', 'bi-box-arrow-in-down', 'Stock in'], ['stock_out.php', 'bi-box-arrow-up', 'Stock out'],
            ['stock_in.php', 'bi-table', 'Stock report'], ['items_management.php', 'bi-box-seam', 'Items'], ['item_prices_management.php', 'bi-tag', 'Prices'],
            ['units_management.php', 'bi-rulers', 'Units'], ['group_management.php', 'bi-collection', 'Groups'], ['inventory-insights.php', 'bi-graph-up', 'Insights'],
        ];
        if (class_exists('MenuConfig')) $links = array_values(array_filter($links, fn($l) => $l[0] === $current || MenuConfig::canAccessPage($l[0])));
        $out = '<nav class="st-nav">';
        foreach ($links as [$p, $i, $t]) $out .= '<a href="' . $p . '"' . ($p === $current ? ' class="on"' : '') . '><i class="bi ' . $i . '"></i> ' . $t . '</a>';
        return $out . '</nav>';
    }

    // In stock per item and unit = received − given out (same rule as before).
    function st_levels($con, string $where = 'TRUE', array $params = []): array
    {
        $r = pg_query_params($con, "SELECT i.item_id, i.item_name, i.category, i.is_active, u.unit_id, u.unit_name,
                COALESCE(a.qty, 0) AS added, COALESCE(o.qty, 0) AS given, COALESCE(a.qty, 0) - COALESCE(o.qty, 0) AS in_stock, a.last_in, o.last_out
            FROM stock_item i
            JOIN (SELECT item_id, unit_id, SUM(quantity_received) AS qty, MAX(date_received) AS last_in FROM stock_add GROUP BY 1, 2) a ON a.item_id = i.item_id
            JOIN stock_item_unit u ON u.unit_id = a.unit_id
            LEFT JOIN (SELECT item_distributed, unit, SUM(quantity_distributed) AS qty, MAX(date) AS last_out FROM stock_out GROUP BY 1, 2) o ON o.item_distributed = i.item_id AND o.unit = u.unit_id
            WHERE $where ORDER BY i.item_name, u.unit_name", $params);
        return $r ? (pg_fetch_all($r) ?: []) : [];
    }

    function st_num($n): string
    {
        return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    }

    // Common styles (printed once in <head>)
    function st_css(): string
    {
        return <<<CSS
        <style>
            .st-nav { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
            .st-nav a { padding: 6px 12px; border-radius: 999px; border: 1px solid var(--rm-line); background: #fff; color: #3c4b6b; font-size: .82rem; font-weight: 600; text-decoration: none; white-space: nowrap; }
            .st-nav a:hover { border-color: #b9c8ee; }
            .st-nav a.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
            .st-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
            .st-pad { padding: 16px; }
            .st-sub { font-size: .78rem; color: var(--rm-sub); }
            .st-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
            .st-head h6 { margin: 0; font-weight: 700; }
            .st-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
            .st-bar .form-label, .st-card .form-label { font-size: .76rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
            table.st-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
            table.st-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 12px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
            table.st-t td { padding: 9px 12px; border-bottom: 1px solid #eef1f5; vertical-align: middle; }
            table.st-t td.num, table.st-t th.num { text-align: right; font-variant-numeric: tabular-nums; }
            table.st-t tr:hover td { background: #fafcff; }
            .st-grid { display: grid; grid-template-columns: minmax(0, 1fr) 400px; gap: 16px; align-items: start; }
            @media (max-width: 1199px) { .st-grid { grid-template-columns: 1fr; } }
            .st-low { color: #b45309; font-weight: 700; } .st-out { color: #b42318; font-weight: 700; } .st-ok { color: #146c2e; font-weight: 700; }
            .st-img { width: 40px; height: 40px; border-radius: 8px; object-fit: cover; background: #eef2f8; display: inline-flex; align-items: center; justify-content: center; color: #9aa3b2; flex: none; }
            .st-card .select2-container { width: 100% !important; }
        </style>
        CSS;
    }
}
