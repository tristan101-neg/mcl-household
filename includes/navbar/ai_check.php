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
        'name' => 'get_household',
        'description' => 'Get one household with all its members.',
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
        'description' => 'Prepare a printable one-household record (head and all members with every field) that the user can print or save as PDF. Use when the user asks for a profile, record sheet, document or PDF of one household or one person; find the household_id first with find_people if needed.',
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
        . "Always cite household ids (and person ids when useful). Be short: plain text or a short bullet list. "
        . "You cannot create PDF files yourself. For one household or person, use household_sheet: it gives the user a printable sheet they can Save as PDF. For a whole barangay PDF, tell the user to use Generate Report in the menu (needs municipality and barangay). For a list or export of residents, use export_persons (CSV) and tell the user the download button is below your answer. "
        . "If the tools cannot answer the question, say so briefly."
        . ($selectedId > 0 ? " The user currently has household #$selectedId selected; 'this household' or 'this record' means that one." : "");

$GLOBALS['ai_downloads'] = [];
$messages = [['role' => 'user', 'content' => $question]];
$answer   = '';

for ($i = 0; $i < 6; $i++) {
    $data = call_api([
        'model'      => 'claude-sonnet-5-5',
        'max_tokens' => 1000,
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
    foreach ($content as $b) {
        if (($b['type'] ?? '') !== 'tool_use') continue;
        $out = run_tool($db, (string)$b['name'], is_array($b['input'] ?? null) ? $b['input'] : []);
        $results[] = [
            'type'        => 'tool_result',
            'tool_use_id' => $b['id'],
            'content'     => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
    }
    $messages[] = ['role' => 'user', 'content' => $results];
}

if (trim($answer) === '') fail(502, 'No answer returned');
echo json_encode(['answer' => trim($answer), 'downloads' => array_values($GLOBALS['ai_downloads'])], JSON_UNESCAPED_UNICODE);