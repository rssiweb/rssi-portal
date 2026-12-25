<?php
/**
 * Page list shared by the Access Panel and the Maintenance Panel.
 * Lists the .php pages in rssi-member and their menu titles, so new pages show up by themselves.
 */

if (!function_exists('pr_page_dir')) {
    function pr_page_dir(): string
    {
        return realpath(__DIR__ . '/../html/rssi-member') ?: (__DIR__ . '/../html/rssi-member');
    }

    /** File names of the pages (*.php) in rssi-member, sorted. */
    function pr_files(): array
    {
        $out = [];
        foreach (glob(pr_page_dir() . '/*.php') ?: [] as $f) {
            if (is_file($f)) $out[] = basename($f);
        }
        natcasesort($out);
        return array_values($out);
    }

    /** page file => ['title' => .., 'section' => .., 'menu' => bool] from the menu config. */
    function pr_titles(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $cache = [];
        $cfg = pr_page_dir() . '/config/menu_config.php';
        try {
            if (!class_exists('MenuConfig') && is_file($cfg)) require_once $cfg;
            if (class_exists('MenuConfig') && method_exists('MenuConfig', 'getAllPages')) {
                foreach ((array) MenuConfig::getAllPages() as $page => $info) {
                    if ($page === 'default' || !is_array($info)) continue;
                    $cache[$page] = [
                        'title' => (string) ($info['title'] ?? ''),
                        'section' => (string) ($info['section'] ?? ''),
                        'menu' => !empty($info['show_in_menu']),
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('page_registry: ' . $e->getMessage());
        }
        return $cache;
    }

    /** A safe page name: letters, digits, _ - . and ending in .php */
    function pr_valid_name(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_.\-]{1,120}\.php$/', $name);
    }
}
