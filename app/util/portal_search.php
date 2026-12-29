<?php
/*
 * Portal search (rssi-member/search.php, search_api.php and the header search bar).
 *
 * Pages: built from what the portal already knows about each page – the menu (config/menu_config.php: title,
 * section) and the page index of the Portal Assistant (chatbot_guide_auto.php: headings, fields, buttons, choices
 * and notes; chatbot_guide.php: step-by-step guides). Nothing is written by hand here, so new pages show up once the
 * index is regenerated. Only pages the person can open are returned (same Access Panel rules as the menu).
 * A page that is not in the menu (it needs a record to be opened, e.g. Applicant Profile) links to the menu page
 * it is opened from.
 *
 * Records: students, associates and applicants by name, ID, phone or email – each only for people who can open the
 * page that lists them (student.php, faculty.php, talent_pool.php).
 */
if (!function_exists('ps_search')) {

    define('PS_STOP', ['the', 'a', 'an', 'to', 'of', 'how', 'do', 'does', 'i', 'my', 'me', 'in', 'on', 'for', 'and', 'or', 'is',
                     'are', 'what', 'where', 'can', 'page', 'want', 'with', 'from', 'it', 'be', 'by', 'at', 'see', 'show', 'open']);

    function ps_norm(string $s): string
    {
        // \p{M}: vowel signs of Hindi and other Indian scripts (शिक्षा, स्वीकृति) are part of the word
        return trim(preg_replace('/\s+/', ' ', mb_strtolower(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $s))));
    }

    /** Query words worth matching (stop words left out unless that is all there is). */
    function ps_tokens(string $q): array
    {
        $all = array_values(array_filter(explode(' ', ps_norm($q)), fn($t) => $t !== ''));
        $t = array_values(array_filter($all, fn($w) => !in_array($w, PS_STOP, true)));
        return array_slice(array_values(array_unique($t ?: $all)), 0, 8);
    }

    /**
     * Pages the Portal Assistant index and the menu do not know (e.g. a page added later): read from the page's own
     * file – headings, labels, placeholders and buttons. Cached in app/cache/portal_search_pages.json (or the system temp
     * folder when that is not writable) and read again
     * only when a file changes. Only real pages (they show the portal header) are read; helpers, APIs, widgets and
     * test / backup files are left out.
     */
    function ps_scan_pages(string $dir, array $known): array
    {
        $cacheFile = __DIR__ . '/../cache/portal_search_pages.json';
        if (!is_writable(dirname($cacheFile)) && !is_writable($cacheFile)) $cacheFile = sys_get_temp_dir() . '/rssi_portal_search_pages.json';   // e.g. app/cache not writable by the web server
        $cache = is_file($cacheFile) ? (json_decode((string)@file_get_contents($cacheFile), true) ?: []) : [];
        $out = []; $dirty = false; $seen = [];
        foreach (glob($dir . '/*.php') ?: [] as $f) {
            $p = basename($f);
            if (isset($known[$p]) || preg_match('/^(z|old_|fixed_|test)|_(api|widget|util|core|data)\.php$|^(get|fetch|process|save|load|export|ajax|check|update|delete|submit|search_|print|pdf_|payment-api|logout|index|redirect|mailer|member_data|inactive_session)/i', $p)) continue;
            $seen[$p] = true;
            $mt = (int)@filemtime($f);
            if (isset($cache[$p]) && (int)$cache[$p]['mt'] === $mt) { if ($cache[$p]['e']) $out[$p] = $cache[$p]['e']; continue; }
            $src = (string)@file_get_contents($f);
            $e = null;
            if (strpos($src, 'includes/header.php') !== false) {
                $html = preg_replace('/<\?(php|=).*?(\?>|$)/s', ' ', $src);                  // keep only the HTML
                $html = preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $html);
                $txt = function ($re) use ($html) {
                    preg_match_all($re, $html, $m);
                    $v = [];
                    foreach ($m[1] as $x) {
                        $x = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($x), ENT_QUOTES, 'UTF-8')));
                        if ($x !== '' && mb_strlen($x) >= 2 && mb_strlen($x) <= 80 && !ps_junk($x)) $v[$x] = true;
                    }
                    return implode(', ', array_slice(array_keys($v), 0, 30));
                };
                $title = '';
                if (preg_match('/<title>([^<]{3,80})<\/title>/i', $html, $m)) $title = trim(preg_replace('/\s*-\s*Phoenix Portal.*$/i', '', $m[1]));
                if ($title === '' || ps_junk($title)) $title = ucwords(str_replace(['-', '_'], ' ', pathinfo($p, PATHINFO_FILENAME)));
                $e = ['t' => $title, 's' => '', 'menu' => false,
                      'h' => $txt('/<h[1-6][^>]*>(.*?)<\/h[1-6]>/is') . ($txt('/class="[^"]*card-title[^"]*"[^>]*>(.*?)<\//is') ? ', ' . $txt('/class="[^"]*card-title[^"]*"[^>]*>(.*?)<\//is') : ''),
                      'f' => $txt('/<label[^>]*>(.*?)<\/label>/is') . ', ' . $txt('/placeholder="([^"]+)"/i'),
                      'a' => $txt('/<button[^>]*>(.*?)<\/button>/is') . ', ' . $txt('/<a[^>]*class="[^"]*btn[^"]*"[^>]*>(.*?)<\/a>/is'),
                      'o' => $txt('/<option[^>]*>(.*?)<\/option>/is'), 'n' => ''];
                foreach (['h', 'f', 'a'] as $k) $e[$k] = trim($e[$k], ', ');
            }
            $cache[$p] = ['mt' => $mt, 'e' => $e]; $dirty = true;
            if ($e) $out[$p] = $e;
        }
        foreach (array_keys($cache) as $p) if (!isset($seen[$p])) { unset($cache[$p]); $dirty = true; }
        if ($dirty) @file_put_contents($cacheFile, json_encode($cache), LOCK_EX);
        return $out;
    }

    /** All pages with their searchable text. Fields: weight for ranking, label for the "matched in" tags. */
    function ps_index(): array
    {
        static $idx = null;
        if ($idx !== null) return $idx;
        $dir = __DIR__ . '/../html/rssi-member';
        $auto = is_file($dir . '/chatbot_guide_auto.php') ? (require $dir . '/chatbot_guide_auto.php') : [];
        $manual = [];
        if (is_file($dir . '/chatbot_guide.php')) {
            require_once $dir . '/chatbot_guide.php';
            if (function_exists('rcb_manual_guides')) $manual = rcb_manual_guides();
        }
        if (!class_exists('MenuConfig')) require_once $dir . '/config/menu_config.php';
        $menu = MenuConfig::getAllPages();
        // pages neither list knows: read from their own files
        $known = $auto;
        $auto += ps_scan_pages($dir, $known);
        // the menu page each link group opens from
        $groupHome = [];
        foreach ($menu as $p => $m) if (!empty($m['link_id']) && !empty($m['show_in_menu']) && !isset($groupHome[$m['link_id']])) $groupHome[$m['link_id']] = strtok($p, '?');
        $idx = [];
        foreach (array_unique(array_merge(array_keys($auto), array_keys($menu))) as $p) {
            if ($p === 'default' || strpos($p, '?') !== false) continue;
            $a = $auto[$p] ?? []; $m = $menu[$p] ?? [];
            $title = $m['title'] ?? ($a['t'] ?? '');
            if ($title === '') continue;
            $inMenu = !empty($m['show_in_menu']) || (!$m && !empty($a['menu']));
            $home = $inMenu ? null : ($groupHome[$m['link_id'] ?? ''] ?? null);
            if ($home === $p) $home = null;
            $idx[$p] = [
                'page' => $p, 'title' => $title, 'section' => (string)($m['section'] ?? ($a['s'] ?? '')), 'menu' => $inMenu, 'home' => $home,
                'fields' => [
                    'h' => [(string)($a['h'] ?? ''), 3, 'On the page'],
                    'a' => [(string)($a['a'] ?? ''), 3, 'Button'],
                    'f' => [(string)($a['f'] ?? ''), 2, 'Field'],
                    'g' => [isset($manual[$p]) ? preg_replace('/\s+/', ' ', $manual[$p]) : '', 2, 'Guide'],
                    'o' => [(string)($a['o'] ?? ''), 1, 'Choice'],
                    'n' => [(string)($a['n'] ?? ''), 1, 'Note'],
                ],
            ];
        }
        return $idx;
    }

    /** How well one query word matches a text: 1 exact word, .8 start of a word, .6 inside a word, .5 a near spelling. */
    function ps_match(string $tok, string $normText, array &$words = null): float
    {
        if ($normText === '' || $tok === '') return 0.0;
        if (preg_match('/(^| )' . preg_quote($tok, '/') . '( |$)/u', $normText)) return 1.0;
        if (mb_strlen($tok) >= 2 && preg_match('/(^| )' . preg_quote($tok, '/') . '/u', $normText)) return 0.8;
        if (mb_strlen($tok) >= 4 && strpos($normText, $tok) !== false) return 0.6;
        $len = mb_strlen($tok);
        if ($len >= 4) {
            $max = $len >= 8 ? 2 : 1;
            $words ??= array_unique(explode(' ', $normText));
            foreach ($words as $w) {
                if (abs(mb_strlen($w) - $len) > $max || $w === '') continue;
                if (levenshtein($tok, $w) <= $max) return 0.5;
                // a typo near the start of a longer word ("concesion" -> "concession…")
                if (mb_strlen($w) > $len && levenshtein($tok, mb_substr($w, 0, $len)) <= $max - ($len < 8 ? 0 : 1) && $len >= 5) return 0.45;
            }
        }
        return 0.0;
    }

    /** Pieces of a field ("a, b, c" or "x / y") that contain one of the words, highlighted. */
    function ps_bits(string $text, array $toks, int $max = 3): array
    {
        $out = [];
        foreach (preg_split('/\s*(?:, | \/ |\. )\s*/u', $text) as $bit) {
            $bit = trim($bit, " \t\"'");
            if ($bit === '' || mb_strlen($bit) < 2 || ps_junk($bit)) continue;
            $n = ps_norm($bit);
            foreach ($toks as $t) if (ps_match($t, $n) > 0) { $out[] = $bit; break; }
            if (count($out) >= $max) break;
        }
        return $out;
    }

    /** Bits of page code that slipped into the index (e.g. "' + response.message + '"). */
    function ps_junk(string $t): bool
    {
        return (bool)preg_match('/[{}<>=]|\'\s*\+|\+\s*\'|\$|^\W+$/u', $t);
    }

    function ps_mark(string $text, array $toks): string
    {
        $h = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $toks = array_filter($toks, fn($t) => mb_strlen($t) >= 2);
        if (!$toks) return $h;
        usort($toks, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return preg_replace('/(' . implode('|', array_map(fn($t) => preg_quote(htmlspecialchars($t, ENT_QUOTES, 'UTF-8'), '/'), $toks)) . ')/iu', '<mark>$1</mark>', $h);
    }

    /**
     * Pages matching the query that the person can open, best first.
     * Each: page, title, section, url, home (menu page it opens from, or null), score, snippet (HTML), tags [[label, HTML]].
     */
    function ps_search(string $q, int $limit = 30, ?callable $canOpen = null): array
    {
        $toks = ps_tokens($q);
        if (!$toks) return [];
        $phrase = ps_norm($q);
        $canOpen ??= fn($p) => class_exists('MenuConfig') ? MenuConfig::canAccessPage($p) : true;
        $res = [];
        foreach (ps_index() as $p => $e) {
            $nt = ps_norm($e['title']); $ns = ps_norm($e['section']);
            $score = 0.0; $hit = 0; $where = []; $sure = 0;
            foreach ($toks as $t) {
                $raw = max(ps_match($t, $nt), ps_match($t, $ns));
                $best = max(ps_match($t, $nt) * 10, ps_match($t, $ns) * 4);
                foreach ($e['fields'] as $k => [$txt, $w, $lab]) {
                    if ($txt === '') continue;
                    $mm = ps_match($t, ps_norm($txt));
                    $m = $mm * $w;
                    if ($m > 0) { $where[$k] = true; $best = max($best, $m); $raw = max($raw, $mm); }
                }
                if ($best > 0) { $hit++; $score += $best; }
                if ($raw >= 0.8) $sure++;                                   // the word itself, not a near spelling
            }
            if (!$hit) continue;
            if ($hit < count($toks) && !$sure) continue;                    // only look-alike words ("NIOS" ~ "iOS"): not a result
            if (count($toks) >= 3 && $hit < ceil(count($toks) * 0.6)) continue;   // a long search: most of its words must be there
            if ($hit < count($toks)) $score *= 0.35 * $hit / count($toks);   // every word found ranks far higher
            if ($phrase !== '' && mb_strlen($phrase) >= 3) {
                if (strpos($nt, $phrase) !== false) $score += 15;
                elseif (strpos($ns . ' ' . $nt, $phrase) !== false) $score += 6;
            }
            if ($e['menu']) $score *= 1.15;                                  // pages people open directly first
            $res[$p] = ['e' => $e, 'score' => $score, 'where' => $where];
        }
        uasort($res, fn($a, $b) => $b['score'] <=> $a['score']);
        $out = [];
        foreach ($res as $p => $r) {
            if (count($out) >= $limit) break;
            $e = $r['e'];
            if (!$canOpen($p)) continue;
            $home = $e['home'] && $canOpen($e['home']) ? $e['home'] : null;
            // snippet: the matching pieces, else what the page shows
            $tags = []; $snip = []; $note = null;
            foreach (['h', 'a', 'f', 'g', 'o', 'n'] as $k) {
                if (empty($r['where'][$k])) continue;
                [$txt, , $lab] = $e['fields'][$k];
                if ($k === 'g') {
                    foreach (ps_bits($txt, $toks, 1) as $b) $snip[] = ps_mark(mb_strimwidth($b, 0, 190, '…'), $toks);
                } elseif ($k === 'n') {
                    // page messages ("… is currently locked for") only when nothing better describes the page
                    foreach (ps_bits($txt, $toks, 1) as $b) $note = $note ?? ps_mark(mb_strimwidth($b, 0, 190, '…'), $toks);
                } else {
                    foreach (ps_bits($txt, $toks, 2) as $b) $tags[] = [$lab, ps_mark(mb_strimwidth($b, 0, 60, '…'), $toks)];
                }
            }
            if (!$snip) {
                // description: what is on the page (its headings), else a page message
                $parts = array_slice(array_values(array_filter(array_unique(array_map(fn($x) => rtrim(trim($x), ' -–:·'), explode(', ', str_replace(' / ', ', ', (string)$e['fields']['h'][0])))),
                    fn($x) => $x !== '' && mb_strlen($x) > 2 && !ps_junk($x))), 0, 7);
                if ($parts) $snip[] = ps_mark(mb_strimwidth('On this page: ' . implode(', ', $parts), 0, 200, '…'), $toks);
                elseif (!empty($note)) $snip[] = $note;
                else {
                    foreach (preg_split('/ \/ /', (string)$e['fields']['n'][0]) as $b) { $b = trim($b); if ($b !== '' && !ps_junk($b) && mb_strlen($b) > 12) { $snip[] = ps_mark(mb_strimwidth($b, 0, 190, '…'), $toks); break; } }
                }
            }
            $out[] = ['page' => $p, 'title' => $e['title'], 'title_html' => ps_mark($e['title'], $toks), 'section' => $e['section'],
                      'url' => $e['menu'] || !$home ? $p : $home, 'direct' => $e['menu'] || !$home, 'home' => $home,
                      'home_title' => $home ? (ps_index()[$home]['title'] ?? $home) : null,
                      'score' => round($r['score'], 2), 'snippet' => implode(' · ', array_slice($snip, 0, 2)), 'tags' => array_slice($tags, 0, 4)];
        }
        return $out;
    }

    /** Close page titles for "Did you mean …" when nothing matched. */
    function ps_suggest(string $q, ?callable $canOpen = null): array
    {
        $canOpen ??= fn($p) => class_exists('MenuConfig') ? MenuConfig::canAccessPage($p) : true;
        $n = ps_norm($q);
        if ($n === '') return [];
        $c = [];
        foreach (ps_index() as $p => $e) {
            if (!$e['menu']) continue;
            $d = levenshtein(mb_substr($n, 0, 60), mb_substr(ps_norm($e['title']), 0, 60));
            $c[$p] = $d;
        }
        asort($c);
        $out = [];
        foreach ($c as $p => $d) { if (count($out) >= 4) break; if ($canOpen($p)) $out[] = ['page' => $p, 'title' => ps_index()[$p]['title']]; }
        return $out;
    }

    /**
     * Students, associates and applicants matching the query (name, ID, phone, email), for people who can open the
     * pages that list them. Each group: ['label', 'open' => page, 'rows' => [[id, name, sub, status, url]]].
     */
    /**
     * Resource Hub documents (table policy) whose name, description or category matches – for those who can open
     * resourcehub.php. Archived ones are left out. Rows: id, name, description, category, issued on, file link, Resource Hub link.
     */
    function ps_documents($con, string $q, int $limit = 8): array
    {
        if (mb_strlen(trim($q)) < 2 || !class_exists('MenuConfig') || !MenuConfig::canAccessPage('resourcehub.php')) return [];
        $toks = ps_tokens($q);
        if (!$toks) return [];
        $r = @pg_query($con, "SELECT policyid, policyname, COALESCE(remarks, '') AS remarks, COALESCE(policytype, '') AS policytype, policydoc, issuedon
                              FROM policy WHERE COALESCE(is_inactive::text, 'false') NOT IN ('true', 't', '1')");
        $phrase = ps_norm($q);
        $hits = [];
        foreach (($r ? pg_fetch_all($r) : []) ?: [] as $d) {
            $nn = ps_norm($d['policyname']); $nr = ps_norm($d['remarks']); $nc = ps_norm($d['policytype']);
            $score = 0.0; $hit = 0;
            foreach ($toks as $t) {
                $best = max(ps_match($t, $nn) * 10, ps_match($t, $nr) * 7, ps_match($t, $nc) * 3);
                if ($best > 0) { $hit++; $score += $best; }
            }
            if (!$hit || $hit < ceil(count($toks) * (count($toks) >= 3 ? 0.6 : 1))) continue;
            if ($phrase !== '' && (strpos($nn, $phrase) !== false || strpos($nr, $phrase) !== false)) $score += 20;
            $hits[] = [$score, $d];
        }
        usort($hits, fn($a, $b) => $b[0] <=> $a[0]);
        return array_map(fn($x) => [
            'id' => (string)$x[1]['policyid'], 'name' => (string)$x[1]['policyname'], 'desc' => (string)$x[1]['remarks'],
            'cat' => (string)$x[1]['policytype'], 'date' => $x[1]['issuedon'] ? date('j M Y', strtotime($x[1]['issuedon'])) : '',
            'file' => (string)$x[1]['policydoc'], 'hub' => 'resourcehub.php?search=' . rawurlencode((string)$x[1]['policyname']),
        ], array_slice($hits, 0, $limit));
    }

    function ps_records($con, string $q, int $limit = 8): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $can = fn($p) => class_exists('MenuConfig') ? MenuConfig::canAccessPage($p) : false;
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $digits = preg_replace('/\D/', '', $q);
        $phone = strlen($digits) >= 6 ? '%' . substr($digits, -10) : '__none__';
        $rows = function (string $sql, array $p) use ($con) { $r = @pg_query_params($con, $sql, $p); return $r ? (pg_fetch_all($r) ?: []) : []; };
        $out = [];
        if ($can('student.php')) {
            $rs = $rows("SELECT student_id, studentname, class, category, COALESCE(NULLIF(filterstatus, ''), 'Active') AS st
                         FROM rssimyprofile_student
                         WHERE student_id ILIKE $1 OR studentname ILIKE $1 OR contact LIKE $2 OR emailaddress ILIKE $1
                         ORDER BY (student_id ILIKE $3) DESC, (COALESCE(NULLIF(filterstatus, ''), 'Active') = 'Active') DESC, studentname LIMIT $4",
                [$like, $phone, $q, $limit]);
            $open = $can('admission_admin.php') ? 'admission_admin.php?student_id=' : null;
            if ($rs) $out[] = ['label' => 'Students', 'icon' => 'bi-mortarboard', 'list' => 'student.php', 'rows' => array_map(fn($x) => [
                $x['student_id'], $x['studentname'], trim('Class ' . $x['class'] . ' · ' . $x['category'], ' ·'), $x['st'],
                $open ? $open . rawurlencode($x['student_id']) : null], $rs)];
        }
        if ($can('faculty.php')) {
            $rs = $rows("SELECT associatenumber, fullname, position, engagement, COALESCE(NULLIF(filterstatus, ''), 'Active') AS st
                         FROM rssimyaccount_members
                         WHERE associatenumber ILIKE $1 OR fullname ILIKE $1 OR phone LIKE $2 OR email ILIKE $1
                         ORDER BY (associatenumber ILIKE $3) DESC, (COALESCE(NULLIF(filterstatus, ''), 'Active') = 'Active') DESC, fullname LIMIT $4",
                [$like, $phone, $q, $limit]);
            $open = $can('hrms.php') && (($GLOBALS['role'] ?? '') === 'Admin') ? 'hrms.php?associatenumber=' : null;
            if ($rs) $out[] = ['label' => 'Associates', 'icon' => 'bi-person-badge', 'list' => 'faculty.php', 'rows' => array_map(fn($x) => [
                $x['associatenumber'], $x['fullname'], trim($x['position'] . ' · ' . $x['engagement'], ' ·'), $x['st'],
                $open ? $open . rawurlencode($x['associatenumber']) : null], $rs)];
        }
        if ($can('talent_pool.php') || $can('applicant_profile.php')) {
            $rs = $rows("SELECT application_number, applicant_name, association, application_status AS st
                         FROM signup
                         WHERE application_number ILIKE $1 OR applicant_name ILIKE $1 OR telephone LIKE $2 OR email ILIKE $1
                         ORDER BY (application_number ILIKE $3) DESC, timestamp DESC NULLS LAST LIMIT $4",
                [$like, $phone, $q, $limit]);
            $open = $can('applicant_profile.php') ? 'applicant_profile.php?application_number=' : null;
            if ($rs) $out[] = ['label' => 'Applicants', 'icon' => 'bi-person-plus', 'list' => 'talent_pool.php', 'rows' => array_map(fn($x) => [
                $x['application_number'], $x['applicant_name'], (string)$x['association'], (string)$x['st'],
                $open ? $open . rawurlencode($x['application_number']) : null], $rs)];
        }
        return $out;
    }
}
