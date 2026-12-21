<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/**
 * mcl_scanner/inc/bootstrap.php — config, session, database and shared helpers of the MCL Cares scanner inside the Household site.
 * Opened from the landing-page login ("Open after login" → MCL). Uses the normal Household login.
 * Scans an MCL Cares QR / code or finds a person by name in citizens_master_list (MCL Cares data).
 * The MCL database is read from .env next to this file, else VOTER_DB_* in includes/config.php.
 */
const HH_URL = '';   // same site: /assets/… works as is
// Config FIRST, then the session (same order as the other Household pages)
$cfg = null;
foreach ([dirname(__DIR__, 2) . '/includes/config.php', rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/') . '/includes/config.php'] as $c) {
    if (is_file($c)) { $cfg = $c; break; }
}
if (!$cfg) { http_response_code(500); exit('Setup error: includes/config.php was not found. Put mcl_scanner next to login.php.'); }
require_once $cfg;
if (session_status() === PHP_SESSION_NONE) session_start();

/* ══════════════════════════════════════════════════════════════════════
   MCL CARES DATA — citizens_master_list in the MCL (Libanan) database.
   Connection: .env next to this file (VOTER_DB_HOST / NAME / USER / PASS),
   else VOTER_DB_* or LIBANAN_DB_* from a loaded config.
   Columns are detected, so the page adapts to the table as it is.
══════════════════════════════════════════════════════════════════════ */
const MCL_TABLE = 'citizens_master_list';
// Where the ID pictures live: local folder first, then the office site
const SC_ID_PIC_DIR = '/home/u562908097/domains/mclcares.com/public_html/sub_domain_office/assets/img/id-picture/';
const SC_ID_PIC_URL = 'https://office.mclcares.com/assets/img/id-picture/';
$ASSET_URL = HH_URL . '/assets';   // male / female placeholders

function mcl_env(): array {
    static $e = null;
    if ($e !== null) return $e;
    $e = [];
    $f = dirname(__DIR__) . '/.env';
    if (is_readable($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) {
            $l = trim($l);
            if ($l === '' || $l[0] === '#' || str_starts_with($l, '//') || strpos($l, '=') === false) continue;
            [$k, $v] = array_map('trim', explode('=', $l, 2));
            $e[$k] = trim($v, "\"'");
        }
    }
    return $e;
}
function mclDB(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $e = mcl_env();
    $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    if (!empty($e['VOTER_DB_NAME'])) {
        $pdo = new PDO('mysql:host=' . ($e['VOTER_DB_HOST'] ?? 'localhost') . ';dbname=' . $e['VOTER_DB_NAME'] . ';charset=utf8mb4',
                       $e['VOTER_DB_USER'] ?? '', $e['VOTER_DB_PASS'] ?? '', $opt);
    } elseif (defined('VOTER_DB_DSN')) {
        $pdo = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, $opt);
    } elseif (defined('LIBANAN_DB_NAME')) {
        $pdo = new PDO('mysql:host=' . LIBANAN_DB_HOST . ';dbname=' . LIBANAN_DB_NAME . ';charset=utf8mb4', LIBANAN_DB_USER, LIBANAN_DB_PASS, $opt);
    } else {
        throw new RuntimeException('MCL database settings not found (.env).');
    }
    return $pdo;
}
// Column names of a table (lower-case => real name)
function mcl_cols(PDO $db, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $c = [];
    foreach ($db->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`') as $r) $c[strtolower($r['Field'])] = $r['Field'];
    return $cache[$table] = $c;
}
// First of the candidate columns that exists
function mcl_pick(array $cols, array $cands): ?string {
    foreach ($cands as $c) if (isset($cols[$c])) return $cols[$c];
    return null;
}
function mcl_q(string $col): string { return '`' . str_replace('`', '', $col) . '`'; }

const MCL_PK_CANDS   = ['citizen_id', 'id', 'master_id', 'cml_id'];   // citizens_master_list uses citizen_id (as on the MCL tagging page)
const MCL_CODE_CANDS = ['qr_code', 'qr', 'code', 'mcl_id', 'control_no', 'control_number', 'id_no', 'id_number', 'card_no',
                        'voter_id', 'vin', 'uid', 'uuid', 'reference_no', 'ref_no', 'res_id'];
const MCL_HH_CANDS   = ['household_id', 'household_no', 'household_number', 'hh_id', 'hh_no', 'family_id', 'family_no'];
const MCL_BD_CANDS   = ['birthdate', 'birthday', 'date_of_birth', 'dob', 'birth_date'];
const MCL_RM_CANDS   = ['remarks', 'remark', 'notes', 'note'];
const MCL_PIC_CANDS  = ['id_picture', 'picture', 'photo', 'image'];
// New ID pictures are saved in the office site's folder (same place the pictures are read from)
function mcl_picWritable(): bool { return is_dir(SC_ID_PIC_DIR) && is_writable(SC_ID_PIC_DIR); }
const MCL_EDIT_ROLES = ['encoder', 'admin'];   // who can edit birthday / remarks
// JSON for every reply. INVALID_UTF8_SUBSTITUTE: a name saved in another character set
// (e.g. Ñ in Latin-1) used to make json_encode return false → an empty reply.
function mcl_json($a): string {
    $j = json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return $j === false ? '{"ok":false,"msg":"The reply could not be prepared."}' : $j;
}
function mcl_out(array $a, int $code = 200): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    echo mcl_json($a);
    exit;
}
const MCL_HIDE       = ['password', 'pass', 'pin', 'token', 'remember_token', 'deleted_at', 'created_at', 'updated_at',
                        'created_by', 'updated_by', 'id_picture', 'picture', 'photo', 'image'];

function mcl_age($birth, $age): string {
    if ($birth && strpos((string)$birth, '0000') !== 0) {
        try { return (string)(new DateTime((string)$birth))->diff(new DateTime('today'))->y; } catch (Throwable $e) {}
    }
    return ($age !== null && $age !== '' && (int)$age > 0) ? (string)(int)$age : '';
}
// Column name → label ("mcl_id" → "MCL ID", "precinct_no" → "Precinct No.")
function mcl_label(string $col): string {
    $w = array_map(function ($x) {
        $u = strtoupper($x);
        if (in_array($u, ['MCL', 'ID', 'QR', 'HH', 'VIN', 'UID', 'TIN'], true)) return $u;
        if ($u === 'NO') return 'No.';
        return ucfirst(strtolower($x));
    }, preg_split('/[_\s]+/', trim($col)));
    return implode(' ', $w);
}
// Same wording as the MCL tagging page's Citizen Details
function mcl_status_label($v): string {
    $v = strtoupper(trim((string)$v));
    return ['Y' => 'Yes', 'N' => 'No', 'U' => 'Undecided'][$v] ?? $v;
}
// Everything the page needs from one row
function mcl_person(array $r, array $cols): array {
    global $ASSET_URL;
    $g = fn(array $c) => ($k = mcl_pick($cols, $c)) !== null ? trim((string)($r[$k] ?? '')) : '';
    $used = [];
    $take = function (array $c) use ($cols, $r, &$used) {
        $k = mcl_pick($cols, $c);
        if ($k === null) return '';
        $used[strtolower($k)] = true;
        return trim((string)($r[$k] ?? ''));
    };
    $pk = mcl_pick($cols, MCL_PK_CANDS) ?? array_values($cols)[0];
    $used[strtolower($pk)] = true;

    // Name: LAST, FIRST MIDDLE EXT from the separate columns; fullname only if those are empty
    $l = $take(['last_name', 'lastname', 'surname']); $f = $take(['first_name', 'firstname']); $m = $take(['middle_name', 'middlename']);
    $x = $take(['ext', 'name_ext', 'suffix', 'extension']);
    $full = $take(['fullname', 'full_name', 'name']);
    // Full name as saved in the master list (like the tagging page); built from the parts if empty
    $name = $full !== '' ? $full
        : trim(preg_replace('/\s+/', ' ', $l . ', ' . $f . ' ' . $m . ' ' . $x), ' ,');
    $sex   = strtoupper($take(['sex', 'gender']));
    $birth = $take(['birthdate', 'birthday', 'date_of_birth', 'dob', 'birth_date']);
    $age   = mcl_age($birth, $take(['age']));
    $bdYmd = ($birth !== '' && strpos($birth, '0000') !== 0 && strtotime($birth)) ? date('Y-m-d', strtotime($birth)) : '';
    $codeCol = null; $code = '';
    foreach (MCL_CODE_CANDS as $c) { if (isset($cols[$c]) && trim((string)($r[$cols[$c]] ?? '')) !== '') { $codeCol = $cols[$c]; $code = trim((string)$r[$codeCol]); $used[$c] = true; break; } }
    $addr  = implode(', ', array_filter([
        $take(['address', 'street', 'house_no']), $take(['purok', 'sitio', 'zone']),
        $take(['barangay', 'brgy']), $take(['municipality', 'city_municipality', 'city', 'town']), $take(['province']),
    ]));
    $status = $take(['voting_status', 'status']);
    $pic   = $take(['id_picture', 'picture', 'photo', 'image']);
    $alt   = $ASSET_URL . '/icon/' . ($sex === 'FEMALE' || $sex === 'F' ? 'female' : 'male') . '.png';
    $photos = $pic !== '' ? ['?img=' . rawurlencode(basename($pic)) . '&w=240'] : [];

    $p = [
        'id'      => (string)$r[$pk],
        'res'     => $code,
        'idType'  => $codeCol ? mcl_label($codeCol) : '',
        'name'    => $name ?: '—',
        'sex'     => $sex === 'M' ? 'MALE' : ($sex === 'F' ? 'FEMALE' : $sex),
        'age'     => $age,
        'birthday'=> $birth !== '' && strtotime($birth) ? date('M j, Y', strtotime($birth)) : '',
        'bdYmd'   => $bdYmd,
        'civil'   => $take(['civil_status', 'civil']),
        'rel'     => $take(['relationship', 'relation', 'position']),
        'phone'   => $take(['cellphone_num', 'contact_no', 'contact_number', 'contact', 'cellphone_no', 'cellphone', 'mobile', 'mobile_no', 'phone']),
        'status'  => $status !== '' ? mcl_status_label($status) : '',
        'vote'    => strtoupper(substr($status, 0, 1)),                       // Y / N / U → icon
        'precinct'  => $take(['precinct_num', 'precinct_no', 'precinct', 'precinct_number', 'clustered_precinct']),
        // Masterlist no.: its own column if there is one, else the record id in citizens_master_list
        'masterlist'=> $take(['masterlist_no', 'masterlist_num', 'master_list_no', 'masterlist_number', 'masterlist', 'ml_no', 'list_no']) ?: (string)$r[$pk],
        'cv'        => $take(['cv', 'cv_no', 'cv_num', 'cv_number']),
        'remarks'   => $take(['remarks', 'remark', 'notes', 'note']),
        'address' => $addr,
        'member'  => ($k = mcl_pick($cols, ['is_mcl_care_member'])) !== null ? ((int)($r[$k] ?? 0) === 1) : null,
        'photos'  => $photos,
        'photoAlt'=> $alt,
        'extra'   => [],
    ];
    // Every other filled column, so nothing in the MCL record is hidden
    foreach (MCL_HIDE as $h) $used[$h] = true;
    foreach (MCL_HH_CANDS as $h) if (isset($cols[$h])) $used[$h] = true;
    foreach ($cols as $lc => $real) {
        if (isset($used[$lc])) continue;
        $v = trim((string)($r[$real] ?? ''));
        if ($v === '' || $v === '0000-00-00' || strlen($v) > 200) continue;
        $p['extra'][] = [mcl_label($real), $v];
        if (count($p['extra']) >= 20) break;
    }
    // Citizen Details — same rows and order as the MCL tagging page
    $na  = fn($v) => ($v === null || $v === '') ? 'N/A' : $v;
    $mun = $take(['municipality', 'city_municipality', 'city', 'town']);
    $brg = $take(['barangay', 'brgy']);
    $bd  = ($birth !== '' && strtotime($birth)) ? date('m/d/Y', strtotime($birth)) : '';
    $p['details'] = [
        ['Full Name', $na($name)],
        ['Municipality', $na($mun)],
        ['Barangay', $na($brg)],
        ['Birthday (M/D/Y)', $na($bd)],
        ['Age', $na($age)],
        ['Mobile Number', $na($p['phone'])],
        ['Precinct Num', $na($p['precinct'])],
        ['Voting Status', $na($p['status'])],
        ['MCL Cares Member', $p['member'] === null ? 'N/A' : ($p['member'] ? 'Yes' : 'No')],
    ];
    foreach (['province' => 'Province', 'ext' => 'Ext'] as $k => $lbl) {
        if (isset($cols[$k]) && trim((string)($r[$cols[$k]] ?? '')) !== '') $p['details'][] = [$lbl, trim((string)$r[$cols[$k]])];
    }
    return $p;
}

// JSON requests always answer in JSON, even after a fatal error or time-out
if (isset($_GET['lookup']) || isset($_GET['find']) || isset($_GET['dash']) || isset($_GET['save']) || isset($_GET['fields']) || isset($_GET['saveall'])) {
    ini_set('display_errors', '0');
    ob_start();
    register_shutdown_function(function () {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
        error_log('mcl_scanner fatal: ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line']);
        while (ob_get_level() > 0) ob_end_clean();
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        $slow = stripos($e['message'], 'Maximum execution time') !== false;
        echo mcl_json(['ok' => false, 'rows' => [], 'msg' => $slow ? 'The search took too long. Type more of the name (e.g. last name and first name).' : 'Server error. Please try again.']);
    });
}

// Must be signed in to the Household site
if (empty($_SESSION['user_id'])) {
    if (isset($_GET['lookup']) || isset($_GET['find']) || isset($_GET['dash']) || isset($_GET['save']) || isset($_GET['fields']) || isset($_GET['saveall'])) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo mcl_json(['ok' => false, 'msg' => 'Your session has ended. Please sign in again.']);
        exit;
    }
    header('Location: /?login=1');
    exit;
}
