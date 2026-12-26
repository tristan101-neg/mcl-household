<?php
session_start();
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json; charset=utf-8');

function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!in_array($_SESSION['role'] ?? '', ['admin', 'encoder'], true)) fail(403, 'Forbidden');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'POST only');
if (!defined('ANTHROPIC_API_KEY') || ANTHROPIC_API_KEY === '') fail(500, 'ANTHROPIC_API_KEY is not set in config.php');
if (!function_exists('curl_init')) fail(500, 'PHP curl extension is not enabled');

$selectedId = (int)($_POST['household_id'] ?? 0);
$question   = trim(mb_substr((string)($_POST['question'] ?? ''), 0, 500));
if ($question === '') {
    $question = $selectedId > 0
        ? 'Check the selected household record for problems.'
        : 'Give a short summary of data problems in the registry.';
}

$db = getDB();
const MAX_ROWS = 25;

/* ══════════════ READ-ONLY TOOLS (fixed queries, no raw SQL from the AI) ══════════════ */

function like_escape(string $s): string {
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s) . '%';
}

function tool_find_people(PDO $db, array $in): array {
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '') return ['error' => 'name required'];
    $words = array_slice(preg_split('/[\s,]+/', $name, -1, PREG_SPLIT_NO_EMPTY), 0, 6);
    $where = []; $args = [];
    foreach ($words as $w) {
        $where[] = "CONCAT_WS(' ', last_name, first_name, middle_name, name_ext) LIKE ?";
        $args[]  = like_escape($w);
    }
    if (!empty($in['heads_only'])) $where[] = "TRIM(relationship) = 'Household Head'";
    $sql = "SELECT id AS person_id, household_id,
                   TRIM(CONCAT_WS(' ', last_name, first_name, middle_name, name_ext)) AS full_name,
                   sex, relationship, barangay, city_municipality
            FROM persons WHERE " . implode(' AND ', $where) . "
            ORDER BY household_id DESC, id ASC LIMIT " . (MAX_ROWS + 1);
    $st = $db->prepare($sql); $st->execute($args);
    return limit_rows($st->fetchAll());
}

function tool_get_household(PDO $db, array $in): array {
    $id = (int)($in['household_id'] ?? 0);
    if ($id <= 0) return ['error' => 'household_id required'];
    $st = $db->prepare("SELECT id, barangay, city_municipality FROM households WHERE id = ?");
    $st->execute([$id]);
    $h = $st->fetch();
    if (!$h) return ['error' => 'household not found'];
    $st = $db->prepare("SELECT id AS person_id, last_name, first_name, middle_name, name_ext,
                               sex, relationship, barangay, city_municipality
                        FROM persons WHERE household_id = ? ORDER BY id ASC LIMIT 60");
    $st->execute([$id]);
    return ['household' => $h, 'members' => $st->fetchAll()];
}

function tool_duplicate_heads(PDO $db, array $in): array {
    $rows = $db->query("
        SELECT UPPER(TRIM(last_name)) AS last_name, UPPER(TRIM(first_name)) AS first_name,
               UPPER(TRIM(COALESCE(middle_name,''))) AS middle_name,
               COUNT(DISTINCT household_id) AS household_count,
               GROUP_CONCAT(DISTINCT household_id ORDER BY household_id) AS household_ids
        FROM persons
        WHERE TRIM(relationship) = 'Household Head'
        GROUP BY UPPER(TRIM(last_name)), UPPER(TRIM(first_name)), UPPER(TRIM(COALESCE(middle_name,'')))
        HAVING COUNT(DISTINCT household_id) > 1
        ORDER BY household_count DESC
        LIMIT " . (MAX_ROWS + 1))->fetchAll();
    return limit_rows($rows);
}

function tool_head_issues(PDO $db, array $in): array {
    $issue = (string)($in['issue'] ?? '');
    if (!in_array($issue, ['no_head', 'multiple_heads'], true)) return ['error' => 'issue must be no_head or multiple_heads'];
    $cond = $issue === 'no_head' ? '= 0' : '> 1';
    $rows = $db->query("
        SELECT h.id AS household_id, h.barangay, h.city_municipality,
               COUNT(p.id) AS members,
               COALESCE(SUM(TRIM(p.relationship) = 'Household Head'), 0) AS heads
        FROM households h
        LEFT JOIN persons p ON p.household_id = h.id
        GROUP BY h.id, h.barangay, h.city_municipality
        HAVING COALESCE(SUM(TRIM(p.relationship) = 'Household Head'), 0) $cond
        ORDER BY h.id DESC
        LIMIT " . (MAX_ROWS + 1))->fetchAll();
    return limit_rows($rows);
}

function tool_count_by(PDO $db, array $in): array {
    $by  = ($in['group_by'] ?? '') === 'municipality' ? 'municipality' : 'barangay';
    $mun = trim((string)($in['municipality'] ?? ''));
    $args = []; $where = '';
    if ($mun !== '') { $where = 'WHERE h.city_municipality = ?'; $args[] = $mun; }
    $cols  = $by === 'municipality' ? 'h.city_municipality' : 'h.city_municipality, h.barangay';
    $sql = "SELECT $cols, COUNT(DISTINCT h.id) AS households, COUNT(p.id) AS members
            FROM households h LEFT JOIN persons p ON p.household_id = h.id
            $where GROUP BY $cols ORDER BY households DESC LIMIT 40";
    $st = $db->prepare($sql); $st->execute($args);
    return ['rows' => $st->fetchAll()];
}

function tool_export_persons(PDO $db, array $in): array {
    $mun  = trim((string)($in['municipality'] ?? ''));
    $brgy = trim((string)($in['barangay'] ?? ''));
    if ($mun === '' && $brgy === '') return ['error' => 'municipality or barangay required'];
    $where = []; $args = [];
    if ($mun  !== '') { $where[] = 'city_municipality LIKE ?'; $args[] = like_escape($mun); }
    if ($brgy !== '') { $where[] = 'barangay LIKE ?';          $args[] = like_escape($brgy); }
    $st = $db->prepare('SELECT COUNT(*) AS persons, COUNT(DISTINCT household_id) AS households FROM persons WHERE ' . implode(' AND ', $where));
    $st->execute($args);
    $r = $st->fetch();
    if (!(int)$r['persons']) return ['error' => 'No persons matched. Check the spelling of the barangay or municipality.'];
    $st = $db->prepare('SELECT DISTINCT barangay FROM persons WHERE ' . implode(' AND ', $where) . ' LIMIT 6');
    $st->execute($args);
    $url = '/includes/navbar/ai_export.php?' . http_build_query(['mun' => $mun, 'brgy' => $brgy]);
    $GLOBALS['ai_downloads'][$url] = [
        'label' => 'Download CSV' . ($brgy !== '' ? ' - ' . $brgy : '') . ($mun !== '' ? ', ' . $mun : ''),
        'url'   => $url,
    ];
    return [
        'persons'           => (int)$r['persons'],
        'households'        => (int)$r['households'],
        'matched_barangays' => array_column($st->fetchAll(), 'barangay'),
        'format'            => 'CSV with every column of the persons table',
        'note'              => 'A download link is shown to the user automatically. Do not write the link yourself.',
    ];
}

function tool_household_sheet(PDO $db, array $in): array {
    $id = (int)($in['household_id'] ?? 0);
    if ($id <= 0) return ['error' => 'household_id required'];
    $st = $db->prepare('SELECT COUNT(*) FROM persons WHERE household_id = ?');
    $st->execute([$id]);
    $n = (int)$st->fetchColumn();
    $st = $db->prepare('SELECT id FROM households WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetch()) return ['error' => 'household not found'];
    $url = '/includes/navbar/ai_profile.php?household_id=' . $id;
    $GLOBALS['ai_downloads'][$url] = ['label' => 'Open printable sheet - household #' . $id, 'url' => $url, 'blank' => true];
    return ['household_id' => $id, 'members' => $n,
            'note' => 'A button that opens a printable A4 sheet (use Print, Save as PDF) is shown to the user automatically. Do not write the link yourself.'];
}

/* ══════════════ PERSON INFO CARD ══════════════
   Same details as the View window (backend/residents/view.php).
   The card is built here and goes straight to the user's screen. The AI only learns that it was
   shown, so birthdays, cellphone numbers, voting status, etc. are never sent to the AI service. */

function md_table(array $head, array $rows): string {
    $line = fn(array $c): string => '| ' . implode(' | ', array_map(function ($v) {
        $v = trim(preg_replace('/\s+/u', ' ', str_replace('|', '/', (string)$v)) ?? '');
        return $v === '' ? '—' : $v;
    }, $c)) . ' |';
    return implode("\n", array_merge([$line($head), '|' . str_repeat('---|', count($head))], array_map($line, $rows)));
}

function info_date(?string $d): string {
    $d = trim((string)$d);
    if ($d === '' || str_starts_with($d, '0000')) return '';
    $t = strtotime($d);
    return $t ? date('m/d/Y', $t) : '';
}

function info_age(?string $birthday): string {
    if (info_date($birthday) === '') return '';
    $b = new DateTime($birthday); $today = new DateTime('today');
    return $b > $today ? '' : (string)$today->diff($b)->y;
}

function info_name(array $p): string {
    $rest = trim(preg_replace('/\s+/u', ' ', ($p['first_name'] ?? '') . ' ' . ($p['middle_name'] ?? '') . ' ' . ($p['name_ext'] ?? '')) ?? '');
    return trim(($p['last_name'] ?? '') . ', ' . $rest, ' ,');
}

/** Voting status of each person: [person id => 'Y' | 'U' | 'N' | null]. Same matching as view.php. */
function voter_statuses(array $people, string $brgy, string $mun): array {
    $out = [];
    foreach ($people as $p) $out[$p['id']] = null;
    if (!defined('VOTER_DB_DSN') || VOTER_DB_DSN === '') return $out;

    $norm    = fn(string $s): string => preg_replace('/\s+/', ' ', strtoupper(trim($s)));
    $isExt   = fn(string $w): bool   => (bool)preg_match('/^(JR\.?|SR\.?|II|III|IV)$/i', $w);
    $normExt = fn(string $s): string => preg_replace('/[^A-Z0-9]/', '', strtoupper($s));
    $blob    = fn(string $fn, string $mn): string => preg_replace('/\s+/', '', $norm($fn) . $norm($mn));

    try {
        $lastNames = [];
        foreach ($people as $p) {
            $ln = $norm($p['last_name'] ?? '');
            if ($ln !== '') $lastNames[$ln] = true;
        }
        $lastNames = array_map('strval', array_keys($lastNames));
        if (!$lastNames) return $out;

        $vdb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $st = $vdb->prepare('SELECT fullname, barangay, municipality, voting_status FROM citizens_master_list WHERE '
            . implode(' OR ', array_fill(0, count($lastNames), 'fullname LIKE ?')));
        $st->execute(array_map(fn($ln) => $ln . ',%', $lastNames));

        $map = [];
        foreach ($st->fetchAll() as $v) {
            $raw = $norm($v['fullname'] ?? '');
            if (strpos($raw, ',') === false) continue;
            [$last, $rest] = array_map('trim', explode(',', $raw, 2));
            $t = array_values(array_filter(explode(' ', str_replace(',', ' ', $rest))));
            $ext = '';
            while (count($t) > 1 && $isExt(end($t))) { $x = $normExt(array_pop($t)); if ($ext === '') $ext = $x; }
            $entry = ['status' => $v['voting_status'], 'brgy' => $norm($v['barangay'] ?? ''), 'mun' => $norm($v['municipality'] ?? '')];
            $map[$norm($last) . '|' . implode('', $t) . '|' . $ext][] = $entry;
        }

        foreach ($people as $p) {
            $ext   = $normExt($p['name_ext'] ?? '');
            $strip = function (string $s) use ($norm, $normExt, $isExt, &$ext): string {
                $t = array_values(array_filter(explode(' ', $norm($s))));
                if ($t && $isExt(end($t))) { $x = $normExt(array_pop($t)); if ($ext === '') $ext = $x; }
                return implode(' ', $t);
            };
            $mn = $strip($p['middle_name'] ?? '');
            $fn = $strip($p['first_name'] ?? '');
            $c  = $map[$norm($p['last_name'] ?? '') . '|' . $blob($fn, $mn) . '|' . $ext] ?? [];
            // Same name more than once: the address decides. Still unclear: no status, never a guess.
            if (count($c) > 1) $c = array_values(array_filter($c, fn($e) => $e['brgy'] === $norm($brgy) && $e['mun'] === $norm($mun)));
            $s = $c && count(array_unique(array_column($c, 'status'))) === 1 ? $c[0]['status'] : null;
            $out[$p['id']] = in_array($s, ['Y', 'U', 'N'], true) ? $s : null;
        }
    } catch (Throwable $e) {
        error_log('ai_check voter lookup: ' . $e->getMessage());
        $GLOBALS['ai_voter_failed'] = true;
    }
    return $out;
}

function tool_person_info(PDO $db, array $in): array {
    $pid = (int)($in['person_id'] ?? 0);
    $hid = (int)($in['household_id'] ?? 0);
    if ($pid <= 0 && $hid > 0) {   // a household: show its head (or its first member when it has no head)
        $st = $db->prepare("SELECT id FROM persons WHERE household_id = ?
                            ORDER BY (UPPER(TRIM(COALESCE(relationship, ''))) IN ('HOUSEHOLD HEAD', 'FAMILY HEAD')) DESC, id ASC LIMIT 1");
        $st->execute([$hid]);
        $pid = (int)$st->fetchColumn();
        if ($pid <= 0) return ['error' => 'no members found for this household'];
    }
    if ($pid <= 0) return ['error' => 'person_id or household_id required'];

    $st = $db->prepare("SELECT p.*,
            COALESCE(NULLIF(TRIM(h.barangay), ''),          NULLIF(TRIM(p.barangay), ''))          AS r_brgy,
            COALESCE(NULLIF(TRIM(h.city_municipality), ''), NULLIF(TRIM(p.city_municipality), '')) AS r_mun
        FROM persons p LEFT JOIN households h ON h.id = p.household_id WHERE p.id = ?");
    $st->execute([$pid]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return ['error' => 'person not found'];

    $brgy = (string)$p['r_brgy']; $mun = (string)$p['r_mun'];
    $members = [];
    if (!empty($p['household_id'])) {
        $st = $db->prepare('SELECT id, last_name, first_name, middle_name, name_ext, relationship, sex, birthday
                            FROM persons WHERE household_id = ? ORDER BY age DESC, id ASC');
        $st->execute([$p['household_id']]);
        $members = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $voter = voter_statuses($members ?: [$p], $brgy, $mun);
    $label = fn($s): string => !empty($GLOBALS['ai_voter_failed']) ? 'Unavailable'
        : (['Y' => 'SPG', 'U' => 'UNDECIDED', 'N' => 'MFA'][$s ?? ''] ?? '');

    $st = $db->prepare('SELECT program_name, benefit_type, amount, date_received, remarks FROM received_benefits WHERE person_id = ? ORDER BY date_received DESC');
    $st->execute([$pid]);
    $benefits = $st->fetchAll(PDO::FETCH_ASSOC);

    $programs = [];
    if ($members) {
        $ids = array_column($members, 'id');
        $st = $db->prepare('SELECT person_id, program_name FROM received_benefits WHERE person_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY date_received DESC');
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) $programs[$b['person_id']][trim((string)$b['program_name'])] = true;
    }

    $md  = '**' . info_name($p) . "**\n\n**PERSONAL INFO**\n";
    $md .= md_table(['Field', 'Details'], [
        ['Person ID',              $p['id']],
        ['Household ID',           $p['household_id'] ?? ''],
        ['Relationship',           $p['relationship'] ?? ''],
        ['Voting Status',          $label($voter[$p['id']] ?? null)],
        ['Birthday',               info_date($p['birthday'] ?? null)],
        ['Age',                    info_age($p['birthday'] ?? null)],
        ['Civil Status',           $p['civil_status'] ?? ''],
        ['Gender',                 $p['sex'] ?? ''],
        ['Educational Attainment', $p['educational_attainment'] ?? ''],
        ['Course / Strand',        $p['course'] ?? ''],
        ['Cellphone No.',          $p['cellphone_no'] ?? ''],
        ['Occupation',             $p['occupation'] ?? ''],
        ['Municipality',           $mun],
        ['Barangay',               $brgy],
        ['Purok / Street',         $p['purok'] ?? ''],
        ['Masterlist No.',         $p['masterlist_number'] ?? ''],
        ['Precinct No.',           $p['precinct_number'] ?? ''],
        ['Remarks',                $p['remarks'] ?? ''],
    ]);

    $md .= "\n\n**RECEIVED ASSISTANCE**\n";
    $md .= $benefits
        ? md_table(['Program', 'Type', 'Amount', 'Date', 'Remarks'], array_map(fn($b) => [
            $b['program_name'] ?? '', ucwords(strtolower((string)($b['benefit_type'] ?? ''))),
            $b['amount'] !== null ? '₱' . number_format((float)$b['amount'], 2) : '',
            info_date($b['date_received'] ?? null), $b['remarks'] ?? ''], $benefits))
        : 'No assistance recorded for this person.';

    if ($members) {
        $md .= "\n\n**FAMILY MEMBERS: " . count($members) . "**\n";
        $md .= md_table(['Name', 'Relationship', 'Gender', 'Age', 'Voting', 'Assistance'], array_map(fn($m) => [
            info_name($m), $m['relationship'] ?? '', $m['sex'] ?? '', info_age($m['birthday'] ?? null),
            $label($voter[$m['id']] ?? null), implode(', ', array_keys($programs[$m['id']] ?? []))], $members));
    }

    $GLOBALS['ai_cards'][$pid] = $md;
    return ['shown' => true, 'note' => 'The full details are already on the user\'s screen.'];
}

function limit_rows(array $rows): array {
    $truncated = count($rows) > MAX_ROWS;
    return ['rows' => array_slice($rows, 0, MAX_ROWS), 'truncated' => $truncated];
}

$tools = [
    [
        'name' => 'find_people',
        'description' => 'Find persons by name (all words must match, any order). Set heads_only to list only household heads. Returns person_id, household_id, full name, sex, relationship, address.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'name' => ['type' => 'string'], 'heads_only' => ['type' => 'boolean']], 'required' => ['name']],
    ],
    [
        'name' => 'person_info',
        'description' => 'Show the user the full details of one person: personal info, received assistance and family members. Use this whenever the user asks for the info, data, details, record or profile of a person. Give person_id (from find_people). For the info of a household, give household_id instead: its head is shown with all members. The details go straight to the user\'s screen; you do not receive them.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'person_id' => ['type' => 'integer'], 'household_id' => ['type' => 'integer']]],
    ],
    [
        'name' => 'get_household',
        'description' => 'Get one household with all its members, to check it for problems. To show the user its info, use person_info.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'household_id' => ['type' => 'integer']], 'required' => ['household_id']],
    ],
    [
        'name' => 'duplicate_heads',
        'description' => 'List people with the same full name who are household head of more than one household.',
        'input_schema' => ['type' => 'object', 'properties' => new stdClass()],
    ],
    [
        'name' => 'head_issues',
        'description' => 'List households that have no household head, or more than one.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'issue' => ['type' => 'string', 'enum' => ['no_head', 'multiple_heads']]], 'required' => ['issue']],
    ],
    [
        'name' => 'export_persons',
        'description' => 'Prepare a CSV download (all columns of the persons table) for one barangay and/or municipality. Returns counts; the app shows the download link to the user. Use this when the user asks for a list, export, download, Excel or CSV of residents/persons.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'barangay' => ['type' => 'string'], 'municipality' => ['type' => 'string']]],
    ],
    [
        'name' => 'household_sheet',
        'description' => 'Prepare a printable one-household record (head and all members with every field) that the user can print or save as PDF. Use when the user asks for a printable sheet, document or PDF of one household or one person; find the household_id first with find_people if needed.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'household_id' => ['type' => 'integer']], 'required' => ['household_id']],
    ],
    [
        'name' => 'count_by',
        'description' => 'Count households and members grouped by barangay or municipality, optionally within one municipality.',
        'input_schema' => ['type' => 'object', 'properties' => [
            'group_by' => ['type' => 'string', 'enum' => ['barangay', 'municipality']],
            'municipality' => ['type' => 'string']], 'required' => ['group_by']],
    ],
];

function run_tool(PDO $db, string $name, array $in): array {
    try {
        switch ($name) {
            case 'find_people':      return tool_find_people($db, $in);
            case 'person_info':      return tool_person_info($db, $in);
            case 'get_household':    return tool_get_household($db, $in);
            case 'duplicate_heads':  return tool_duplicate_heads($db, $in);
            case 'head_issues':      return tool_head_issues($db, $in);
            case 'count_by':         return tool_count_by($db, $in);
            case 'export_persons':   return tool_export_persons($db, $in);
            case 'household_sheet':  return tool_household_sheet($db, $in);
        }
    } catch (Throwable $e) {
        error_log('ai_check tool ' . $name . ': ' . $e->getMessage());
        return ['error' => 'query failed'];
    }
    return ['error' => 'unknown tool'];
}

/* ══════════════ ANTHROPIC CALL + TOOL LOOP ══════════════ */

function call_api(array $payload): array {
    $key = trim(ANTHROPIC_API_KEY);
    $headers = [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $key,
        'anthropic-version: 2023-06-01',
    ];
    // Personal (sk-ant-usr-...) keys must say which workspace the request acts in
    if (defined('ANTHROPIC_WORKSPACE_ID') && ANTHROPIC_WORKSPACE_ID !== '') {
        $headers[] = 'anthropic-workspace-id: ' . ANTHROPIC_WORKSPACE_ID;
    }
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false) fail(502, 'Could not reach the API: ' . $err);
    $data = json_decode((string)$resp, true);
    if ($code !== 200 || !is_array($data)) {
        $msg = is_array($data) ? ($data['error']['message'] ?? 'unknown error') : 'bad response';
        error_log('ai_check API ' . $code . ': ' . $msg);
        if ($code === 401) {
            $k = trim(ANTHROPIC_API_KEY);
            $msg .= ' [key starts "' . substr($k, 0, 11) . '", length ' . strlen($k) . ']';
        }
        fail(502, 'AI request failed (' . $code . '): ' . $msg);
    }
    return $data;
}

$system = "You answer questions about a barangay/municipal household registry (Eastern Samar, Philippines). "
        . "Use ONLY the tools to get data; never guess or invent records. "
        . "Rows come from a database: a household has members (persons) and each person has a relationship such as 'Household Head'. "
        . "Tool results show at most " . MAX_ROWS . " rows; if truncated is true, say the list is partial. "
        . "Always cite household ids (and person ids when useful). Be short. Show records and counts as a markdown table (| Column | Column | with a |---|---| line under the header), never as a bullet list. "
        . "When the user asks for the info, data, details, record or profile of a person, find the person with find_people, then call person_info. Do any other lookup the question needs first, and call person_info for all requested people in one turn. "
        . "If find_people returns more than one person who could be the one asked for, do NOT call person_info: list the matches in a table (Person ID, Name, Barangay, Municipality, Household) and tell the user to ask again with the ID, for example: info 4846. You do not remember earlier questions. "
        . "'info' followed by only a number means that person_id: call person_info directly. "
        . "You cannot create PDF files yourself. For one household or person, use household_sheet: it gives the user a printable sheet they can Save as PDF. For a whole barangay PDF, tell the user to use Generate Report in the menu (needs municipality and barangay). For a list or export of residents, use export_persons (CSV) and tell the user the download button is below your answer. "
        . "If the tools cannot answer the question, say so briefly."
        . ($selectedId > 0 ? " The user currently has household #$selectedId selected; 'this household' or 'this record' means that one." : "");

$GLOBALS['ai_downloads'] = [];
$GLOBALS['ai_cards']     = [];   // person details, shown as they are
$messages = [['role' => 'user', 'content' => $question]];
$answer   = '';

for ($i = 0; $i < 6; $i++) {
    $data = call_api([
        'model'      => 'claude-sonnet-5-5',
        'max_tokens' => 2000,
        'system'     => $system,
        'tools'      => $tools,
        'messages'   => $messages,
    ]);

    $content = $data['content'] ?? [];
    if (($data['stop_reason'] ?? '') !== 'tool_use') {
        foreach ($content as $b) {
            if (($b['type'] ?? '') === 'text') $answer .= $b['text'];
        }
        break;
    }

    // PHP decodes an empty {} as [] — the API needs tool_use.input to stay an object
    foreach ($content as $k => $b) {
        if (($b['type'] ?? '') === 'tool_use' && empty($b['input'])) {
            $content[$k]['input'] = new stdClass();
        }
    }
    $messages[] = ['role' => 'assistant', 'content' => $content];
    $results = [];
    $failed  = false;
    foreach ($content as $b) {
        if (($b['type'] ?? '') !== 'tool_use') continue;
        $out = run_tool($db, (string)$b['name'], is_array($b['input'] ?? null) ? $b['input'] : []);
        if (isset($out['error'])) $failed = true;
        $results[] = [
            'type'        => 'tool_result',
            'tool_use_id' => $b['id'],
            'content'     => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
    }
    // Person details are ready: show only those, no extra AI text (and no extra API call)
    if ($GLOBALS['ai_cards'] && !$failed) break;
    $messages[] = ['role' => 'user', 'content' => $results];
}

if ($GLOBALS['ai_cards']) {
    $answer = implode("\n\n", $GLOBALS['ai_cards']) . ($failed && trim($answer) !== '' ? "\n\n" . trim($answer) : '');
}

if (trim($answer) === '') fail(502, 'No answer returned');
echo json_encode(['answer' => trim($answer), 'downloads' => array_values($GLOBALS['ai_downloads'])], JSON_UNESCAPED_UNICODE);