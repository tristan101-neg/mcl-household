<?php
require_once __DIR__ . '/../../includes/config.php';

header('Content-Type: application/json; charset=utf-8');

try {

    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $raw  = trim($_GET['q']            ?? '');
    $mun  = trim($_GET['municipality'] ?? '');
    $brgy = trim($_GET['barangay']     ?? '');

    if ($raw === '' && $mun === '' && $brgy === '') {
        echo json_encode([]);
        exit;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    $norm        = fn($s) => preg_replace('/\s+/', ' ', strtoupper(trim($s ?? '')));
    $stripSuffix = fn(string $s): string =>
        preg_replace('/\s+(JR\.?|SR\.?|I{2,4}|IV|V?I*)$/i', '', trim($s));

    // ── VOTER MAP  (key => ['pic' => id_picture, 'status' => Y|N|U]) ───────────
    $voterMap = [];
    try {
        $voterDb = new PDO(
            'mysql:host=localhost;dbname=u562908097_libanan_web;charset=utf8mb4',
            'u562908097_libananweb',
            'K@chinas1910447',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );

        $voters = $voterDb->query(
            "SELECT fullname, barangay, municipality, id_picture, voting_status
             FROM citizens_master_list WHERE voting_status IN ('Y','N','U')"
        )->fetchAll();

        foreach ($voters as $v) {
            $raw2 = $norm($v['fullname']);
            $raw2 = $stripSuffix($raw2);

            if (strpos($raw2, ',') !== false) {
                [$last, $rest] = array_map('trim', explode(',', $raw2, 2));
                $parts  = array_filter(array_values(explode(' ', $rest)));
                $middle = count($parts) > 1 ? array_pop($parts) : '';
                $first  = implode(' ', $parts);
            } else {
                $parts  = array_filter(explode(' ', $raw2));
                $first  = array_shift($parts) ?? '';
                $last   = array_pop($parts)   ?? '';
                $middle = implode(' ', $parts);
            }

            $key = $norm($last)          . '|' . $norm($first)  . '|' . $norm($middle) . '||' .
                   $norm($v['barangay']) . '|' . $norm($v['municipality']);

            $voterMap[$key] = [
                'pic'    => $v['id_picture'] ?? '',
                'status' => strtoupper(trim($v['voting_status'] ?? '')),
            ];
        }
    } catch (Exception $e) {
        error_log("Voter DB error: " . $e->getMessage());
    }

    // ── Parse query tokens ────────────────────────────────────────────────────
    $tokens        = [];
    $parsedLast    = '';
    $parsedFirst   = '';
    $parsedMiddle  = '';

    if ($raw !== '') {
        if (str_contains($raw, ',')) {
            // "LASTNAME, FIRSTNAME MIDDLENAME" format
            [$parsedLast, $right] = array_map('trim', explode(',', $raw, 2));
            $parts = preg_split('/\s+/', $right);
            $parsedFirst  = $parts[0] ?? '';
            $parsedMiddle = $parts[1] ?? '';
            $tokens = array_filter([$parsedLast, $parsedFirst, $parsedMiddle]);
        } else {
            $tokens = array_values(array_filter(preg_split('/\s+/', strtoupper($raw))));
        }
    }

    // ── Build broad SQL to fetch candidates ──────────────────────────────────
    // We fetch broadly then rank in PHP — similar to how search engines
    // retrieve candidates then rank by relevance score
    $conditions = [];
    $params     = [];
    $orClauses  = [];

    if ($raw !== '') {
        if ($parsedLast !== '' && $parsedFirst !== '') {
            // Structured "LAST, FIRST" search
            $conditions[] = "p.last_name LIKE :ln";
            $params[':ln'] = $parsedLast . '%';
            if ($parsedFirst !== '') {
                $conditions[] = "p.first_name LIKE :fn";
                $params[':fn'] = $parsedFirst . '%';
            }
        } else {
            // Unstructured — broad OR across all name fields + phonetic fallback
            foreach ($tokens as $i => $token) {
                $key = ":t{$i}";
                $orClauses[] = "(p.last_name   LIKE {$key}s
                              OR p.first_name  LIKE {$key}s
                              OR p.middle_name LIKE {$key}s)";
                $params["{$key}s"] = $token . '%';

                // Also match anywhere in string (for middle-of-name searches)
                $orClauses[] = "(p.last_name   LIKE {$key}c
                              OR p.first_name  LIKE {$key}c
                              OR p.middle_name LIKE {$key}c)";
                $params["{$key}c"] = '%' . $token . '%';
            }
            if (!empty($orClauses)) {
                $conditions[] = '(' . implode(' OR ', $orClauses) . ')';
            }
        }
    }

    if ($mun  !== '') { $conditions[] = "COALESCE(h.city_municipality, p.city_municipality) = :mun";  $params[':mun']  = $mun;  }
    if ($brgy !== '') { $conditions[] = "COALESCE(h.barangay, p.barangay) = :brgy";                   $params[':brgy'] = $brgy; }

    if (empty($conditions)) { echo json_encode([]); exit; }

    // Fetch a wider pool — we rank and trim in PHP
    $stmt = $db->prepare("
         SELECT
            p.id, p.last_name, p.first_name, p.middle_name, p.name_ext,
            p.sex, p.age, p.birthday, p.relationship, p.household_id, p.profile_image,
            COALESCE(h.barangay,          p.barangay)          AS barangay,
            COALESCE(h.city_municipality, p.city_municipality)  AS city_municipality,
            COALESCE(h.province,          p.province)           AS province,
            (
                SELECT CONCAT_WS(' ', hp.last_name, hp.first_name, hp.middle_name, hp.name_ext)
                FROM persons hp
                WHERE hp.household_id = p.household_id AND hp.relationship = 'Household Head'
                LIMIT 1
            ) AS family_head
        FROM persons p
        LEFT JOIN households h ON h.id = p.household_id
        WHERE " . implode(' AND ', $conditions) . "
        ORDER BY p.last_name ASC, p.first_name ASC
        LIMIT 200
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── Relevance scoring ─────────────────────────────────────────────────────
    // Score each result 0-100 based on how well it matches the query.
    // Higher = better match, like Google's internal ranking signal.

    function relevanceScore(array $r, array $tokens, string $parsedLast, string $parsedFirst, string $parsedMiddle): int
    {
        $score = 0;
        $ln = strtoupper($r['last_name']   ?? '');
        $fn = strtoupper($r['first_name']  ?? '');
        $mn = strtoupper($r['middle_name'] ?? '');
        $fullConcat = $ln . ' ' . $fn . ' ' . $mn;

        // ── Exact structured match (highest confidence) ──
        if ($parsedLast !== '' && $parsedFirst !== '') {
            if ($ln === strtoupper($parsedLast) && str_starts_with($fn, strtoupper($parsedFirst))) $score += 100;
            elseif (str_starts_with($ln, strtoupper($parsedLast)) && str_starts_with($fn, strtoupper($parsedFirst))) $score += 80;
            if ($parsedMiddle !== '' && str_starts_with($mn, strtoupper($parsedMiddle))) $score += 15;
            return $score;
        }

        // ── Token-based scoring ──
        foreach ($tokens as $token) {
            $t = strtoupper($token);

            // Exact field match
            if ($ln === $t) $score += 60;
            elseif ($fn === $t) $score += 55;
            elseif ($mn === $t) $score += 40;

            // Prefix match (starts with)
            elseif (str_starts_with($ln, $t)) $score += 45;
            elseif (str_starts_with($fn, $t)) $score += 40;
            elseif (str_starts_with($mn, $t)) $score += 25;

            // Contains (anywhere)
            elseif (str_contains($ln, $t)) $score += 20;
            elseif (str_contains($fn, $t)) $score += 18;
            elseif (str_contains($mn, $t)) $score += 10;

            // Fuzzy: Levenshtein distance (typo tolerance)
            // Only apply to tokens 3+ chars to avoid noise
            elseif (strlen($t) >= 3) {
                $distLn = levenshtein($t, substr($ln, 0, strlen($t)));
                $distFn = levenshtein($t, substr($fn, 0, strlen($t)));
                if ($distLn === 1) $score += 15;        // 1 typo in last name
                elseif ($distFn === 1) $score += 12;    // 1 typo in first name
                elseif ($distLn === 2 && strlen($t) >= 5) $score += 5;  // 2 typos in long token
                elseif ($distFn === 2 && strlen($t) >= 5) $score += 4;

                // Soundex match (sounds like — catches Maranatha/Maranata etc.)
                if (soundex($t) === soundex($ln)) $score += 8;
                elseif (soundex($t) === soundex($fn)) $score += 6;
            }
        }

        // Bonus: all tokens matched somewhere
        $allMatched = true;
        foreach ($tokens as $token) {
            $t = strtoupper($token);
            if (!str_contains($fullConcat, $t)) { $allMatched = false; break; }
        }
        if ($allMatched && count($tokens) > 1) $score += 20;

        // Bonus: Household Head (more prominent record)
        if (strtoupper($r['relationship'] ?? '') === 'HOUSEHOLD HEAD') $score += 5;

        return $score;
    }

    // ── Score + filter low-relevance results ──────────────────────────────────
    $scored = [];
    foreach ($rows as $row) {
        $s = relevanceScore($row, $tokens, $parsedLast, $parsedFirst, $parsedMiddle);
        if ($s > 0) $scored[] = ['row' => $row, 'score' => $s];
    }

    // Sort descending by score (best match first)
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

    // Take top 50 results
    $scored = array_slice($scored, 0, 50);
    $rows   = array_column($scored, 'row');

        // ── Tag each row with voting_status + picture ──────────────────────────────
        if (!defined('VOTER_PIC_DIR')) {
            define('VOTER_PIC_DIR', '/home/u562908097/domains/mclcares.com/public_html/sub_domain_office/assets/img/id-picture/');
        }

        foreach ($rows as &$r) {
        $combined = trim($norm($r['first_name']) . ' ' . $norm($r['middle_name']));
        $combined = $stripSuffix($combined);

        $parts  = array_filter(array_values(explode(' ', $combined)));
        $middle = count($parts) > 1 ? array_pop($parts) : '';
        $first  = implode(' ', $parts);

        $key = $norm($r['last_name']) . '|' .
               $first                . '|' .
               $middle               . '||' .
               $norm($r['barangay']) . '|' .
               $norm($r['city_municipality']);

        if (array_key_exists($key, $voterMap)) {
            $picFile = basename($voterMap[$key]['pic'] ?? '');
            $picExists = $picFile !== ''
                && preg_match('/\.(jpe?g|png|gif|webp)$/i', $picFile)
                && file_exists(VOTER_PIC_DIR . $picFile);

            $r['is_voter']      = $voterMap[$key]['status'] === 'Y';
            $r['voter_picture'] = $picExists ? $picFile : '';
            $r['voting_status'] = $voterMap[$key]['status']; // 'Y' | 'N' | 'U'
        } else {
            $r['is_voter']      = false;
            $r['voter_picture'] = '';
            $r['voting_status'] = '';
        }
    }
    unset($r);

    echo json_encode(array_values($rows));

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}