<?php
require_once __DIR__ . '/../../includes/config.php';

// Release the session lock right away so parallel requests don't queue up.
if (session_status() === PHP_SESSION_NONE) session_start();
$loggedIn = isset($_SESSION['username']);   // same check as includes/header.php
session_write_close();

// Resident data: signed-in staff only
if (!$loggedIn) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Please log in.']);
    exit;
}

// Compress the JSON (200 rows compress very well)
if (!ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
header('Content-Type: application/json; charset=utf-8');

/* Voter DB credentials come from includes/config.php:
   VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS */

$normalize = fn(string $s): string =>
    preg_replace('/\s+/', ' ', strtoupper(trim($s)));

/** Extension words. (V is NOT included: it is a common middle initial.) */
$isSuffix = fn(string $w): bool =>
    (bool) preg_match('/^(JR\.?|SR\.?|II|III|IV)$/i', $w);

/** Extension without dots/spaces, upper-case (JR., Jr → JR). */
$normExt = fn(string $s): string =>
    preg_replace('/[^A-Z0-9]/', '', strtoupper($s));

$makeBlob = fn(string $fn, string $mn): string =>
    preg_replace('/\s+/', '', $normalize($fn) . $normalize($mn));

/** Name parts of a person for matching: [blob, ext, first, middle]. */
$personParts = function (array $p) use ($normalize, $normExt, $isSuffix, $makeBlob): array {
    $ext   = $normExt($p['name_ext'] ?? '');
    $strip = function (string $s) use ($normalize, $normExt, $isSuffix, &$ext): string {
        $t = array_values(array_filter(explode(' ', $normalize($s))));
        if ($t && $isSuffix(end($t))) {
            $x = $normExt(array_pop($t));
            if ($ext === '') $ext = $x;
        }
        return implode(' ', $t);
    };
    $mn = $strip($p['middle_name'] ?? '');
    $fn = $strip($p['first_name']  ?? '');
    return [$makeBlob($fn, $mn), $ext, $fn, $mn];
};

/** Escape LIKE wildcards in user input */
$likeEsc = fn(string $s): string => addcslashes($s, '%_\\');

$t0 = microtime(true);

try {
    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $raw  = trim($_GET['q']            ?? '');
    $mun  = trim($_GET['municipality'] ?? '');
    $brgy = trim($_GET['barangay']     ?? '');

    // all=1 (Residents page): every match, no 200 limit. Other pages keep the limit.
    $all  = ($_GET['all'] ?? '') === '1';

    // A single character is too broad unless a location is chosen
    if (!$all && $raw !== '' && mb_strlen($raw) < 2 && $mun === '' && $brgy === '') {
        echo json_encode([]);
        exit;
    }

    $conditions = [];
    $params     = [];

    if ($raw !== '') {
        $esc = $likeEsc($raw);
        // Prefix match on each name column + word-start match ("cruz" finds "DELA CRUZ").
        $nameConds = [
            'p.last_name   LIKE :kw_a',
            'p.first_name  LIKE :kw_b',
            'p.middle_name LIKE :kw_c',
            'p.last_name   LIKE :kw_d',
            'p.first_name  LIKE :kw_e',
        ];
        $params[':kw_a'] = $esc . '%';
        $params[':kw_b'] = $esc . '%';
        $params[':kw_c'] = $esc . '%';
        $params[':kw_d'] = '% ' . $esc . '%';
        $params[':kw_e'] = '% ' . $esc . '%';

        // Household id: exact match, only when the input is numeric
        if (ctype_digit($raw)) {
            $nameConds[]     = 'p.household_id = :hid';
            $params[':hid']  = (int) $raw;
        }
        $conditions[] = '(' . implode(' OR ', $nameConds) . ')';
    }

    // No COALESCE() around columns, so indexes can be used.
    if ($mun !== '') {
        $conditions[] = "(h.city_municipality = :mun OR (h.city_municipality IS NULL AND p.city_municipality = :mun2))";
        $params[':mun']  = $mun;
        $params[':mun2'] = $mun;
    }
    if ($brgy !== '') {
        $conditions[] = "(h.barangay = :brgy OR (h.barangay IS NULL AND p.barangay = :brgy2))";
        $params[':brgy']  = $brgy;
        $params[':brgy2'] = $brgy;
    }

    $where = $conditions ? implode(' AND ', $conditions) : '1=1';

    $stmt = $db->prepare("
        SELECT
            p.id, p.last_name, p.first_name, p.middle_name, p.name_ext,
            p.sex, p.age, p.birthday, p.occupation, p.relationship, p.household_id,
            p.profile_image, p.remarks,
            p.id_type, p.res_id, p.id_number,
            COALESCE(h.barangay,          p.barangay)          AS barangay,
            COALESCE(h.city_municipality, p.city_municipality) AS city_municipality,
            COALESCE(h.province,          p.province)          AS province
        FROM persons p
        LEFT JOIN households h ON h.id = p.household_id
        WHERE " . $where . "
        ORDER BY p.last_name ASC, p.first_name ASC
        " . ($all ? '' : 'LIMIT 200') . "
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $tMain = microtime(true);

    // Capped at 200: tell the page how many rows match in total
    if (!$all && count($rows) >= 200) {
        $cs = $db->prepare("SELECT COUNT(*) FROM persons p LEFT JOIN households h ON h.id = p.household_id WHERE $where");
        $cs->execute($params);
        header('X-Total-Count: ' . (int) $cs->fetchColumn());
    }

    if (empty($rows)) {
        echo json_encode([]);
        exit;
    }

    /* ── Family head: one query per 1000 households (instead of one per row) ── */
    $heads  = [];
    $hhIds  = [];
    foreach ($rows as $r) {
        if (!empty($r['household_id'])) $hhIds[(int) $r['household_id']] = true;
    }
    foreach (array_chunk(array_keys($hhIds), 1000) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $hs = $db->prepare("
            SELECT household_id,
                   CONCAT_WS(' ', last_name, first_name, middle_name, name_ext) AS head_name
            FROM persons
            WHERE household_id IN ($ph) AND relationship = 'Household Head'
        ");
        $hs->execute($chunk);
        foreach ($hs->fetchAll(PDO::FETCH_ASSOC) as $h) {
            if (!isset($heads[$h['household_id']])) $heads[$h['household_id']] = $h['head_name'];
        }
    }
    foreach ($rows as &$r) {
        $r['family_head'] = $heads[$r['household_id']] ?? null;
    }
    unset($r);

    /* ── Voter lookup ──
       Matching names against the voter list is the slow part, so every result
       is remembered in a small file. After 10 minutes the remembered results are
       still used right away, and refreshed AFTER the page has its answer, so
       nobody waits for it. Older than 24 hours: matched again first.
       Resident data itself is always read fresh. */
    $freshFor = 600;      // seconds before a background refresh
    $maxAge   = 86400;    // seconds a remembered result may still be shown

    $cacheFile = '';
    foreach ([sys_get_temp_dir(), dirname(__DIR__, 3)] as $dir) {   // temp folder, else above the web root
        if ($dir !== '' && @is_dir($dir) && @is_writable($dir)) {
            $cacheFile = rtrim($dir, '/\\') . '/voter_match_' . md5(__FILE__) . '.json';
            break;
        }
    }
    $cache = ['t' => time(), 'm' => []];
    if ($cacheFile !== '' && @is_file($cacheFile)) {
        $saved = json_decode((string) @file_get_contents($cacheFile), true);
        if (isset($saved['t'], $saved['m']) && is_array($saved['m']) && time() - $saved['t'] < $maxAge) $cache = $saved;
        unset($saved);
    }

    // Written to a temp file first, so a reader never sees half a file
    $saveCache = function (array $cache) use ($cacheFile): bool {
        if ($cacheFile === '' || ($js = json_encode($cache)) === false) return false;
        $tmp = $cacheFile . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $js) === false) return false;
        @chmod($tmp, 0600);
        if (@rename($tmp, $cacheFile)) return true;
        @unlink($tmp);
        return false;
    };

    // Parts of each person that the match depends on, and one key for them
    $people  = [];   // key → [last name, blob, ext, barangay, municipality]
    $rowKeys = [];
    foreach ($rows as $i => $r) {
        [$blob, $ext] = $personParts($r);
        $parts = [
            $normalize($r['last_name'] ?? ''), $blob, $ext,
            $normalize($r['barangay'] ?? ''), $normalize($r['city_municipality'] ?? ''),
        ];
        $k = md5(implode('|', $parts));
        $rowKeys[$i] = $k;
        $people[$k]  = $parts;
    }

    /** Match people against the voter DB: key → [status, picture] or null. Returns null if the DB failed. */
    $matchVoters = function (array $people) use ($normalize, $normExt, $isSuffix): ?array {
        $result = array_fill_keys(array_keys($people), null);
        $names  = [];   // last names to look for
        $needed = [];   // only voters matching a listed person are kept (saves memory)
        foreach ($people as [$ln, $blob, $ext]) {
            if ($ln === '') continue;
            $names[$ln] = true;
            $needed[$ln . '|' . $blob . '|' . $ext] = true;
        }
        if (!$names || !defined('VOTER_DB_DSN')) return $result;

        $found = [];
        $take  = function (array $v, array $wanted) use (&$found, $needed, $normalize, $normExt, $isSuffix): void {
            $full  = $v['fullname'] ?? '';
            $comma = strpos($full, ',');
            if ($comma !== false) {
                $last = $normalize(substr($full, 0, $comma));
                if (!isset($wanted[$last])) return;             // quick skip: nobody listed has this last name
                $rest = $normalize(str_replace(',', ' ', substr($full, $comma + 1)));
            } else {
                $t    = array_values(array_filter(explode(' ', $normalize($full))));
                $last = array_pop($t) ?? '';
                if (!isset($wanted[$last])) return;
                $rest = implode(' ', $t);
            }
            $t   = array_values(array_filter(explode(' ', $rest)));
            $ext = '';
            while (count($t) > 1 && $isSuffix(end($t))) {
                $x = $normExt(array_pop($t));
                if ($ext === '') $ext = $x;
            }
            $key = $last . '|' . implode('', $t) . '|' . $ext;
            if (!isset($needed[$key])) return;
            $found[$key][] = [
                'status'  => $v['voting_status'] ?? '',
                'picture' => $v['id_picture'] ?? '',
                'brgy'    => $normalize($v['barangay'] ?? ''),
                'mun'     => $normalize($v['municipality'] ?? ''),
            ];
        };

        try {
            $vdb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $select = 'SELECT fullname, barangay, municipality, id_picture, voting_status FROM citizens_master_list';
            $names  = array_map('strval', array_keys($names));
            $all    = array_flip($names);
            $scan   = count($names) > 400;   // many last names: reading the list once is faster

            if (!$scan) {
                try {
                    // Few last names: use the index (last_name_key)
                    foreach (array_chunk($names, 200) as $chunk) {
                        $st = $vdb->prepare("$select WHERE last_name_key IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
                        $st->execute($chunk);
                        $wanted = array_flip($chunk);     // e.g. PENA / PEÑA: count each voter once
                        while ($v = $st->fetch()) $take($v, $wanted);
                    }
                } catch (PDOException $e) {
                    error_log('Voter index unavailable, reading the whole list: ' . $e->getMessage());
                    $found = [];
                    $scan  = true;
                }
            }
            if ($scan) {
                // One pass over the list, row by row, so it stays light on memory
                if ($vdb->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    $vdb->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                }
                $st = $vdb->query($select);
                while ($v = $st->fetch()) $take($v, $all);
            }
        } catch (Throwable $e) {
            error_log('Voter DB error: ' . $e->getMessage());
            return null;
        }

        foreach ($people as $k => [$ln, $blob, $ext, $brgy, $mun]) {
            $hits = $found[$ln . '|' . $blob . '|' . $ext] ?? [];
            if (count($hits) > 1) {
                $hits = array_values(array_filter($hits, fn($h) => $h['brgy'] === $brgy && $h['mun'] === $mun));
                if (count($hits) > 1 && count(array_unique(array_column($hits, 'status'))) !== 1) $hits = [];
            }
            if ($hits) $result[$k] = [$hits[0]['status'], $hits[0]['picture']];
        }
        return $result;
    };

    // Only people with no remembered result are matched now
    $new = array_diff_key($people, $cache['m']);
    if ($new) {
        $m = $matchVoters($new);
        if ($m !== null) {
            $cache['m'] = $m + $cache['m'];
            $saveCache($cache);
        }
    }

    $tVoter = microtime(true);

    /* ── Attach voter status to each person ── */
    foreach ($rows as $i => &$row) {
        $v = $cache['m'][$rowKeys[$i]] ?? null;
        $row['voter_status']  = $v && in_array($v[0], ['Y', 'N', 'U'], true) ? $v[0] : null;
        $row['is_voter']      = $row['voter_status'] === 'Y';
        $row['voter_picture'] = $v[1] ?? '';
        // Full list: leave out empty fields, so there is less to download
        if ($all) $row = array_filter($row, fn($x) => $x !== null && $x !== '' && $x !== false);
    }
    unset($row);

    // Timing shows in DevTools → Network → request → Timing/Server-Timing
    $tEnd = microtime(true);
    header(sprintf('Server-Timing: main;dur=%.0f, voter;dur=%.0f, php;dur=%.0f',
        ($tMain - $t0) * 1000, ($tVoter - $tMain) * 1000, ($tEnd - $tVoter) * 1000));

    header('X-Voter-Matched: ' . count($new));   // 0 = everything came from the remembered results
    echo json_encode($rows);

    /* ── Refresh the remembered matches after the page has its answer ── */
    $finish = function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request'
            : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : '');
    if ($all && !$conditions && $finish !== '' && $cacheFile !== '' && time() - $cache['t'] >= $freshFor) {
        ignore_user_abort(true);
        @set_time_limit(120);
        while (ob_get_level()) ob_end_flush();
        flush();
        $finish();
        $lock = @fopen($cacheFile . '.lock', 'c');
        if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {   // one refresh at a time
            $m = $matchVoters($people);
            if ($m !== null) $saveCache(['t' => time(), 'm' => $m]);
            flock($lock, LOCK_UN);
        }
    }

} catch (Exception $e) {
    http_response_code(500);
    error_log('search_api error: ' . $e->getMessage());
    echo json_encode(['error' => 'Search failed.']);
}