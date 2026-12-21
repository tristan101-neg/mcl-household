<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/config.php';
$action = $_GET['action'] ?? '';

/* ── Voter matching helpers (same as view.php) ───────────────────────── */
$normalize = fn(string $s): string =>
    preg_replace('/\s+/', ' ', strtoupper(trim($s)));

$isSuffix = fn(string $w): bool =>
    (bool) preg_match('/^(JR\.?|SR\.?|II|III|IV|V)$/i', $w);

$makeBlob = fn(string $fn, string $mn): string =>
    preg_replace('/\s+/', '', $normalize($fn) . $normalize($mn));

/* ── Build voter map ─────────────────────────────────────────────────── */
function buildVoterMap(callable $normalize, callable $isSuffix, callable $makeBlob): array {
    $voterMap = [];
    try {
        $voterDb = new PDO(
            VOTER_DB_DSN,
            VOTER_DB_USER,
            VOTER_DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );

        $voters = $voterDb->query("
            SELECT fullname, barangay, municipality, id_picture
            FROM citizens_master_list
            WHERE voting_status IN ('Y','N','U')
        ")->fetchAll();

        foreach ($voters as $v) {
            $raw = $normalize($v['fullname'] ?? '');
            if ($raw === '') continue;

            if (strpos($raw, ',') !== false) {
                [$last, $rest] = array_map('trim', explode(',', $raw, 2));
            } else {
                $toks = array_values(array_filter(explode(' ', $raw)));
                $last = array_pop($toks) ?? '';
                $rest = implode(' ', $toks);
            }

            $tokens = array_values(array_filter(explode(' ', $rest)));
            while (count($tokens) > 1 && $isSuffix(end($tokens))) array_pop($tokens);

            $blobA = $makeBlob($tokens[0] ?? '', implode(' ', array_slice($tokens, 1)));
            $blobB = null;
            if (count($tokens) >= 2) {
                $blobB = $makeBlob(
                    $tokens[0] . ' ' . $tokens[1],
                    implode(' ', array_slice($tokens, 2))
                );
            }

            $pic     = $v['id_picture'] ?? '';
            $brgyKey = $normalize($v['barangay']    ?? '');
            $munKey  = $normalize($v['municipality'] ?? '');
            $lastKey = $normalize($last);
            $suffix  = '||' . $brgyKey . '|' . $munKey;

            $voterMap[$lastKey . '|' . $blobA . $suffix] = $pic;
            if ($blobB !== null && $blobB !== $blobA) {
                $voterMap[$lastKey . '|' . $blobB . $suffix] = $pic;
            }
        }
    } catch (Exception $e) {
        error_log('Voter DB error in api.php: ' . $e->getMessage());
    }
    return $voterMap;
}

/* ── isVoter helper (same as view.php) ───────────────────────────────── */
function lookupVoter(array $r, array $voterMap, callable $normalize, callable $makeBlob,
                     string $brgy = '', string $city = ''): string
{
    $blob    = $makeBlob($r['first_name'] ?? '', $r['middle_name'] ?? '');
    $lastKey = $normalize($r['last_name'] ?? '');
    $brgyKey = $normalize($brgy ?: ($r['barangay']          ?? ''));
    $munKey  = $normalize($city ?: ($r['city_municipality'] ?? ''));
    $key     = $lastKey . '|' . $blob . '||' . $brgyKey . '|' . $munKey;
    return $voterMap[$key] ?? '';
}

try {
    $db = getDB();

    // ── HOUSEHOLD PREVIEW (edit mode pre-fill) ────────────────────────────
    if ($action === 'household_preview') {
        $hhId = intval($_GET['id'] ?? 0);
        if (!$hhId) { echo json_encode([]); exit; }
        $stmt = $db->prepare("
            SELECT id, household_id, last_name, first_name, middle_name,
                   name_ext, age, birthday, sex, relationship,
                   province, city_municipality, barangay
            FROM persons
            WHERE household_id = ?
            ORDER BY FIELD(relationship, 'Household Head', 'Spouse', 'Son', 'Daughter', 'Other')
        ");
        $stmt->execute([$hhId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $voterMap = buildVoterMap($normalize, $isSuffix, $makeBlob);
        foreach ($rows as &$r) {
            $r['voter_picture'] = lookupVoter($r, $voterMap, $normalize, $makeBlob);
        }

        if (isset($_GET['debug'])) {
            $out = [];
            foreach ($rows as $r) {
                $last = $normalize($r['last_name']);
                $out[] = [
                    'looking_for' => $last . '|' . $makeBlob($r['first_name'], $r['middle_name'])
                                . '||' . $normalize($r['barangay']) . '|' . $normalize($r['city_municipality']),
                    'voter_keys_with_same_last_name' => array_values(array_filter(
                        array_keys($voterMap),
                        fn($k) => strpos($k, $last . '|') === 0
                    )),
                ];
            }
            echo json_encode($out, JSON_PRETTY_PRINT);
            exit;
        }
        unset($r);

        echo json_encode(array_values($rows));
        exit;
    }

    // ── SEARCH HEADS (household head search in add.php) ───────────────────
    if ($action === 'search_heads') {
        $q = trim($_GET['q'] ?? '');
        if (strlen($q) < 1) { echo json_encode([]); exit; }

        $words = preg_split('/\s+/', $q);
        $words = array_filter($words, fn($w) => strlen($w) >= 1);
        if (empty($words)) { echo json_encode([]); exit; }

        $conditions = [];
        $params     = [];
        foreach ($words as $i => $word) {
            $key  = ':w' . $i;
            $like = '%' . $word . '%';
            $conditions[] = "(
                p.last_name   LIKE $key
                OR p.first_name  LIKE $key
                OR p.middle_name LIKE $key
                OR p.name_ext    LIKE $key
            )";
            $params[$key] = $like;
        }
        $where = implode(' AND ', $conditions);

        $stmt = $db->prepare("
            SELECT
                p.id,
                p.household_id,
                p.last_name,
                p.first_name,
                p.middle_name,
                p.name_ext,
                p.age,
                p.birthday,
                p.sex,
                p.relationship,
                p.province,
                p.city_municipality,
                p.barangay
            FROM persons p
            WHERE p.relationship = 'Household Head'
            AND ($where)
            ORDER BY p.last_name ASC, p.first_name ASC
            LIMIT 20
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $voterMap = buildVoterMap($normalize, $isSuffix, $makeBlob);
        foreach ($rows as &$r) {
            $r['voter_picture'] = lookupVoter($r, $voterMap, $normalize, $makeBlob);
        }
        unset($r);

        echo json_encode(array_values($rows));
        exit;
    }

    // ── UNKNOWN ACTION ────────────────────────────────────────────────────
    http_response_code(400);
    echo json_encode(['error' => 'Unknown action: ' . htmlspecialchars($action)]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}