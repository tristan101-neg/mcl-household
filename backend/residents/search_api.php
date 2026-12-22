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

    /* ── Voter lookup ── */
    $voterMap = [];
    $voterOk  = true;   // false when the voter DB failed (nothing is remembered then)

    /* Matching names against the voter list is the slow part, so each person's
       result is remembered for 10 minutes. Resident data itself is always read
       fresh; a changed name or address is matched again right away. */
    $cacheTtl  = 600;
    $cacheFile = sys_get_temp_dir() . '/voter_match_' . md5(__FILE__) . '.json';
    $cache     = ['t' => time(), 'm' => []];
    if (is_file($cacheFile)) {
        $c = json_decode((string) @file_get_contents($cacheFile), true);
        if (isset($c['t'], $c['m']) && is_array($c['m']) && time() - $c['t'] < $cacheTtl) $cache = $c;
    }

    // Key per row: name + address (everything the match depends on)
    $rowKeys = [];
    $toMatch = [];   // rows with no remembered result
    foreach ($rows as $i => $r) {
        [$blob, $ext] = $personParts($r);
        $k = md5(implode('|', [
            $normalize($r['last_name'] ?? ''), $blob, $ext,
            $normalize($r['barangay'] ?? ''), $normalize($r['city_municipality'] ?? ''),
        ]));
        $rowKeys[$i] = $k;
        if (!array_key_exists($k, $cache['m'])) $toMatch[$i] = true;
    }

    if ($toMatch && defined('VOTER_DB_DSN')) {
        $lastNames = [];
        $needed    = [];   // only voters matching a listed person are kept (saves memory)
        foreach ($toMatch as $i => $_) {
            $r  = $rows[$i];
            $ln = $normalize($r['last_name'] ?? '');
            if ($ln === '') continue;
            $lastNames[$ln] = true;
            [$blob, $ext] = $personParts($r);
            $needed[$ln . '|' . $blob . '|' . $ext] = true;
        }
        $lastNames = array_map('strval', array_keys($lastNames));

        if (!empty($lastNames)) {
            try {
                $voterDb = new PDO(
                    VOTER_DB_DSN,
                    VOTER_DB_USER,
                    VOTER_DB_PASS,
                    [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_PERSISTENT         => true,   // reuse connection between requests
                    ]
                );

                // 200 last names at a time, so a long list stays light on memory
                foreach (array_chunk($lastNames, 200) as $chunk) {
                    $inChunk = array_flip($chunk);
                    $voters = [];
                    try {
                        // FAST: indexed generated column (see indexes.sql)
                        $ph = implode(',', array_fill(0, count($chunk), '?'));
                        $vstmt = $voterDb->prepare("
                            SELECT fullname, barangay, municipality, id_picture, voting_status
                            FROM   citizens_master_list
                            WHERE  last_name_key IN ($ph)
                        ");
                        $vstmt->execute($chunk);
                        $voters = $vstmt->fetchAll();
                    } catch (PDOException $e) {
                        // FALLBACK: column not created yet → old LIKE chain (slow)
                        error_log('Voter fast path unavailable: ' . $e->getMessage());
                        $orConds = [];
                        $vparams = [];
                        foreach ($chunk as $i => $ln) {
                            $orConds[] = "fullname LIKE :ln{$i}";
                            $vparams[":ln{$i}"] = $ln . ',%';
                        }
                        $vstmt = $voterDb->prepare("
                            SELECT fullname, barangay, municipality, id_picture, voting_status
                            FROM   citizens_master_list
                            WHERE  (" . implode(' OR ', $orConds) . ")
                        ");
                        $vstmt->execute($vparams);
                        $voters = $vstmt->fetchAll();
                    }

                    foreach ($voters as $v) {
                        $rawV = $normalize($v['fullname'] ?? '');
                        if ($rawV === '') continue;

                        if (strpos($rawV, ',') !== false) {
                            [$last, $rest] = array_map('trim', explode(',', $rawV, 2));
                        } else {
                            $tokens = array_values(array_filter(explode(' ', $rawV)));
                            $last   = array_pop($tokens) ?? '';
                            $rest   = implode(' ', $tokens);
                        }

                        $rest   = str_replace(',', ' ', $rest);
                        $tokens = array_values(array_filter(explode(' ', $rest)));
                        $ext    = '';
                        while (count($tokens) > 1 && $isSuffix(end($tokens))) {
                            $x = $normExt(array_pop($tokens));
                            if ($ext === '') $ext = $x;
                        }

                        $fnA   = $tokens[0] ?? '';
                        $mnA   = implode(' ', array_slice($tokens, 1));
                        $blobA = $makeBlob($fnA, $mnA);

                        $blobB = null;
                        if (count($tokens) >= 2) {
                            $fnB   = $tokens[0] . ' ' . $tokens[1];
                            $mnB   = implode(' ', array_slice($tokens, 2));
                            $blobB = $makeBlob($fnB, $mnB);
                        }

                        $lastKey = $normalize($last);
                        if (!isset($inChunk[$lastKey])) continue;   // e.g. PENA / PEÑA: count each voter once

                        $entry = [
                            'status'  => $v['voting_status'] ?? '',
                            'picture' => $v['id_picture'] ?? '',
                            'brgy'    => $normalize($v['barangay'] ?? ''),
                            'mun'     => $normalize($v['municipality'] ?? ''),
                        ];

                        $keyA = $lastKey . '|' . $blobA . '|' . $ext;
                        if (isset($needed[$keyA])) $voterMap[$keyA][] = $entry;
                        if ($blobB !== null && $blobB !== $blobA) {
                            $keyB = $lastKey . '|' . $blobB . '|' . $ext;
                            if (isset($needed[$keyB])) $voterMap[$keyB][] = $entry;
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('Voter DB error: ' . $e->getMessage());
                $voterMap = [];
                $voterOk  = false;
            }
        }
    }

    $tVoter = microtime(true);

    /* ── Attach voter status to each person ── */
    foreach ($rows as $i => &$row) {
        $k = $rowKeys[$i];
        if (!isset($toMatch[$i])) {
            $voterInfo = $cache['m'][$k];   // remembered: null or [status, picture]
            $voterInfo = $voterInfo ? ['status' => $voterInfo[0], 'picture' => $voterInfo[1]] : null;
        } else {
            $lastKey = $normalize($row['last_name']  ?? '');
            [$blob, $ext] = $personParts($row);
            $brgyKey = $normalize($row['barangay']          ?? '');
            $munKey  = $normalize($row['city_municipality'] ?? '');

            $candidates = $voterMap[$lastKey . '|' . $blob . '|' . $ext] ?? [];
            $voterInfo  = null;

            if (count($candidates) === 1) {
                $voterInfo = $candidates[0];
            } elseif (count($candidates) > 1) {
                $sameAddr = array_values(array_filter($candidates, fn($c) =>
                    $c['brgy'] === $brgyKey && $c['mun'] === $munKey
                ));

                if (count($sameAddr) === 1) {
                    $voterInfo = $sameAddr[0];
                } elseif (count($sameAddr) > 1
                          && count(array_unique(array_column($sameAddr, 'status'))) === 1) {
                    $voterInfo = $sameAddr[0];
                }
            }
            $cache['m'][$k] = $voterInfo ? [$voterInfo['status'], $voterInfo['picture']] : null;
        }

        $status = $voterInfo['status'] ?? null;
        $row['voter_status']  = in_array($status, ['Y', 'N', 'U'], true) ? $status : null;
        $row['is_voter']      = $row['voter_status'] === 'Y';
        $row['voter_picture'] = $voterInfo['picture'] ?? '';
    }
    unset($row);

    // Save the new matches (written to a temp file first, so a reader never sees half a file)
    if ($toMatch && $voterOk && defined('VOTER_DB_DSN')) {
        $tmp = $cacheFile . '.' . bin2hex(random_bytes(4));
        $js  = json_encode($cache);
        if ($js !== false && @file_put_contents($tmp, $js) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $cacheFile)) @unlink($tmp);
        }
    }

    // Timing shows in DevTools → Network → request → Timing/Server-Timing
    $tEnd = microtime(true);
    header(sprintf('Server-Timing: main;dur=%.0f, voter;dur=%.0f, php;dur=%.0f',
        ($tMain - $t0) * 1000, ($tVoter - $tMain) * 1000, ($tEnd - $tVoter) * 1000));

    echo json_encode($rows);

} catch (Exception $e) {
    http_response_code(500);
    error_log('search_api error: ' . $e->getMessage());
    echo json_encode(['error' => 'Search failed.']);
}