<?php
/**
 * includes/voter_match.php  —  shared voter matching (single source of truth)
 *
 * Used by: household_list.php (households) and dashboard.php.
 * Replaces the copy-pasted helpers / voter-map code in each page so both
 * pages share ONE cache file and always match voters the same way.
 *
 * REQUIREMENTS
 *   - $db (PDO to the local household DB) must exist BEFORE this include.
 *   - Include it at the TOP LEVEL of the page (not inside a function), because
 *     it defines closures as plain variables:
 *       $normalize $isSuffix $normExt $makeBlob $personParts $pickVoter
 *       $findVoter  and  $voterMap
 *
 * MATCH RULE
 *   Name + extension (JR/SR/II/III/IV).  Found once → use it.  Found 2+ →
 *   check barangay + municipality: exactly one match, or several with the same
 *   status → use it; otherwise null (never guess).
 *
 * Force a rebuild (admin only): add ?refresh=1 to any page that includes this.
 */

if (!defined('VOTER_CACHE_TTL')) define('VOTER_CACHE_TTL', 600);

/** Upper-case, collapse whitespace, trim. */
$normalize = fn(?string $s): string =>
    preg_replace('/\s+/', ' ', strtoupper(trim((string)$s)));

/** Extension words. (V is NOT included: it is a common middle initial.) */
$isSuffix = fn(string $w): bool =>
    (bool) preg_match('/^(JR\.?|SR\.?|II|III|IV)$/i', $w);

/** Extension without dots/spaces, upper-case (JR., Jr → JR). */
$normExt = fn(?string $s): string =>
    preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$s));

/** blob = strip_all_spaces( normalize(fn) . normalize(mn) ) */
$makeBlob = fn(string $fn, string $mn = ''): string =>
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

/** Voter DB connection (unbuffered: rows stream instead of loading all into RAM). */
if (!function_exists('getVoterDB')) {
    function getVoterDB(): ?PDO {
        static $voterDb = null;
        if ($voterDb === null) {
            if (!defined('VOTER_DB_DSN')) {
                error_log('Voter DB constants are missing in config.php');
                return null;
            }
            try {
                $opts = [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ];
                if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                    $opts[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = false;
                }
                $voterDb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, $opts);
            } catch (Exception $e) {
                error_log('Voter DB connection failed: ' . $e->getMessage());
                return null;
            }
        }
        return $voterDb;
    }
}

/* ── Surnames that exist in OUR persons table (all of them, not just the
 *    current page's filter, so every page shares the same cache). ── */
$vmNeeded = [];
foreach ($db->query("SELECT DISTINCT last_name FROM persons")->fetchAll(PDO::FETCH_COLUMN) as $ln) {
    $vmNeeded[$normalize((string)$ln)] = true;
}

$vmCacheFile = sys_get_temp_dir() . '/hh_voter_map_v4.cache';

$vmReadCache = function () use ($vmCacheFile): ?array {
    if (!is_file($vmCacheFile)) return null;
    $raw = @file_get_contents($vmCacheFile);
    if ($raw === false) return null;
    $tmp = @unserialize($raw, ['allowed_classes' => false]);
    return (is_array($tmp) && isset($tmp['built'], $tmp['surnames'], $tmp['map'])) ? $tmp : null;
};

/** Build voterMap[ "LAST|FIRSTMIDDLEBLOB|EXT" ] = [ ['pic','status','brgy','mun'], ... ] */
$vmBuild = function () use ($vmNeeded, $normalize, $normExt, $isSuffix, $makeBlob): ?array {
    $voterDb = getVoterDB();
    if (!$voterDb) return null;
    $map = [];
    try {
        // No status filter: a blank-status voter still counts for uniqueness.
        $stmt = $voterDb->query("
            SELECT fullname, barangay, municipality, id_picture, voting_status
            FROM   citizens_master_list
        ");
        while ($v = $stmt->fetch()) {
            $raw = $normalize($v['fullname'] ?? '');
            if ($raw === '') continue;

            if (strpos($raw, ',') !== false) {
                [$last, $rest] = array_map('trim', explode(',', $raw, 2));
            } else {
                $tokens = array_values(array_filter(explode(' ', $raw)));
                $last   = array_pop($tokens) ?? '';
                $rest   = implode(' ', $tokens);
            }

            $lastKey = $normalize($last);
            if (!isset($vmNeeded[$lastKey])) continue;     // skip voters nobody here shares a surname with

            $rest   = str_replace(',', ' ', $rest);
            $tokens = array_values(array_filter(explode(' ', $rest)));
            $ext    = '';
            while (count($tokens) > 1 && $isSuffix(end($tokens))) {
                $x = $normExt(array_pop($tokens));
                if ($ext === '') $ext = $x;
            }

            // Candidate A: tokens[0] = first name, rest = middle
            $blobA = $makeBlob($tokens[0] ?? '', implode(' ', array_slice($tokens, 1)));
            // Candidate B: two-word first name
            $blobB = count($tokens) >= 2
                ? $makeBlob($tokens[0] . ' ' . $tokens[1], implode(' ', array_slice($tokens, 2)))
                : null;

            $entry = [
                'pic'    => $v['id_picture'] ?? '',
                'status' => strtoupper(trim($v['voting_status'] ?? '')),
                'brgy'   => $normalize($v['barangay']     ?? ''),
                'mun'    => $normalize($v['municipality'] ?? ''),
            ];

            $map[$lastKey . '|' . $blobA . '|' . $ext][] = $entry;
            if ($blobB !== null && $blobB !== $blobA) {
                $map[$lastKey . '|' . $blobB . '|' . $ext][] = $entry;
            }
        }
        $stmt->closeCursor();
    } catch (Exception $e) {
        error_log('Voter query failed: ' . $e->getMessage());
        return null;
    }
    return $map;
};

$vmForce = !empty($_GET['refresh'])
    && session_status() === PHP_SESSION_ACTIVE
    && ($_SESSION['role'] ?? '') === 'admin';

$vmCache = $vmReadCache();

$vmStale = static fn(?array $c, array $needed): bool =>
    $c === null || (time() - $c['built']) >= VOTER_CACHE_TTL || array_diff_key($needed, $c['surnames']) !== [];

if ($vmForce || $vmStale($vmCache, $vmNeeded)) {
    $vmLock    = @fopen($vmCacheFile . '.lock', 'c');
    $vmGotLock = !$vmLock || flock($vmLock, LOCK_EX | LOCK_NB);

    // Another request is rebuilding: use the stale copy if we have one,
    // otherwise wait for it and read what it wrote.
    if (!$vmGotLock && $vmCache === null && $vmLock) {
        flock($vmLock, LOCK_EX);
        $vmCache   = $vmReadCache();
        $vmGotLock = $vmStale($vmCache, $vmNeeded);
    }

    if ($vmGotLock) {
        $vmMap = $vmBuild();
        if ($vmMap !== null) {
            $vmCache = ['built' => time(), 'surnames' => $vmNeeded, 'map' => $vmMap];
            $vmTmp   = $vmCacheFile . '.' . getmypid() . '.tmp';
            if (@file_put_contents($vmTmp, serialize($vmCache), LOCK_EX) !== false) {
                @rename($vmTmp, $vmCacheFile);
            }
        }
    }
    if ($vmLock) { flock($vmLock, LOCK_UN); fclose($vmLock); }
}

$voterMap = $vmCache['map'] ?? [];
unset($vmCache, $vmNeeded, $vmMap, $vmLock, $vmGotLock, $vmTmp);

/** Several candidates → disambiguate by address. */
$pickVoter = function (array $candidates, string $brgyKey, string $munKey): ?array {
    if (count($candidates) === 1) return $candidates[0];
    if (count($candidates) > 1) {
        $sameAddr = array_values(array_filter($candidates, fn($c) =>
            $c['brgy'] === $brgyKey && $c['mun'] === $munKey
        ));
        if (count($sameAddr) === 1) return $sameAddr[0];
        if (count($sameAddr) > 1
            && count(array_unique(array_column($sameAddr, 'status'))) === 1) {
            return $sameAddr[0];
        }
    }
    return null;
};

/** Find the voter entry for a person row (needs last/first/middle/name_ext). */
$findVoter = function (array $p, string $brgyKey, string $munKey)
        use (&$voterMap, $normalize, $makeBlob, $personParts, $pickVoter): ?array {

    $lastKey = $normalize($p['last_name'] ?? '');
    [$blob, $ext, $fn, $mn] = $personParts($p);

    $candidates = $voterMap[$lastKey . '|' . $blob . '|' . $ext] ?? [];

    if (!$candidates) {
        $fnTokens = array_values(array_filter(explode(' ', $fn)));
        if (count($fnTokens) >= 2) {
            $blobB = $makeBlob(
                $fnTokens[0] . ' ' . $fnTokens[1],
                trim(implode(' ', array_slice($fnTokens, 2)) . ' ' . $mn)
            );
            $candidates = $voterMap[$lastKey . '|' . $blobB . '|' . $ext] ?? [];
        }
    }
    return $pickVoter($candidates, $brgyKey, $munKey);
};