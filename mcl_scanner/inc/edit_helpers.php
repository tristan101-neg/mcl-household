<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ══ EDIT ALL INFO ════════════════════════════════════════════════════
   GET  ?fields=1&pid=<id>   → the fields in MCL_FORM of the record, with their value and kind
   POST ?saveall=1  pid, f={"col":"value",…}  → saves only the columns that changed
   Encoder / admin only. Key, audit and password-like columns are never shown or saved;
   the photo goes through ?save=1 (same rules as before). */
const MCL_DEATH_CANDS = ['date_of_death', 'death_date', 'deathdate', 'date_died', 'dod'];
// The Edit info form: only these fields, in this order.
// label => possible column names (the first one that exists in the table is used)
const MCL_FORM = [
    'First Name'       => ['first_name', 'firstname'],
    'Middle Name'      => ['middle_name', 'middlename'],
    'Last Name'        => ['last_name', 'lastname', 'surname'],
    'Name Ext'         => ['ext', 'name_ext', 'suffix', 'extension'],
    'Gender'           => ['gender', 'sex'],
    'Street'           => ['street', 'street_name', 'street_address', 'house_street', 'purok_street', 'address'],
    'Barangay'         => ['barangay', 'brgy'],
    'Municipality'     => ['municipality', 'city_municipality', 'city', 'town'],
    'Precinct Number'  => ['precinct_num', 'precinct_no', 'precinct', 'precinct_number', 'clustered_precinct'],
    'Marital Status'   => ['marital_status', 'civil_status', 'civil'],
    'Birthdate'        => MCL_BD_CANDS,
    'Cellphone Number' => ['cellphone_num', 'cellphone_no', 'cellphone_number', 'cellphone', 'contact_no', 'contact_number', 'contact', 'mobile', 'mobile_no', 'phone'],
    'Email'            => ['email', 'email_address', 'email_add'],
    'Voting Status'    => ['voting_status'],
    'Remarks'          => MCL_RM_CANDS,
    'Date of Death'    => MCL_DEATH_CANDS,
    'Is ID Printed'    => ['is_id_printed', 'id_printed', 'is_printed', 'printed'],
    'Temp CV'          => ['temp_cv'],
    'Occupation'       => ['occupation', 'job', 'work'],
];
// Columns the database fills in by itself (they can't be saved)
function mcl_isGenerated(PDO $db, string $col): bool {
    static $gen = null;
    if ($gen === null) {
        $gen = [];
        foreach ($db->query('SHOW COLUMNS FROM ' . mcl_q(MCL_TABLE)) as $c)
            if (preg_match('/GENERATED|VIRTUAL|PERSISTENT/i', (string)$c['Extra']) && stripos((string)$c['Extra'], 'DEFAULT_GENERATED') === false) $gen[strtolower($c['Field'])] = true;
    }
    return isset($gen[strtolower($col)]);
}
function mcl_fieldDefs(PDO $db): array {
    static $defs = null;
    if ($defs !== null) return $defs;
    // column => [place in the form, label]
    $cols = mcl_cols($db, MCL_TABLE);
    $want = []; $missing = [];
    foreach (MCL_FORM as $label => $cands) {
        $col = mcl_pick($cols, $cands);
        if ($col === null) $missing[] = $label;
        else $want[$col] = [count($want), $label];
    }
    if ($missing) error_log('mcl edit form: no column in ' . MCL_TABLE . ' for: ' . implode(', ', $missing));
    $defs = [];
    foreach ($db->query('SHOW COLUMNS FROM ' . mcl_q(MCL_TABLE)) as $c) {
        $f = (string)$c['Field']; $lc = strtolower($f); $raw = (string)$c['Type']; $t = strtolower($raw);
        if ($c['Key'] === 'PRI' || stripos((string)$c['Extra'], 'auto_increment') !== false) continue;
        if (!isset($want[$f]) || mcl_isGenerated($db, $f)) continue;                 // only the fields in MCL_FORM
        $isBd = in_array($lc, MCL_BD_CANDS, true) || in_array($lc, MCL_DEATH_CANDS, true);   // date boxes
        $d = ['col' => $f, 'label' => $want[$f][1], 'null' => $c['Null'] === 'YES', 'kind' => 'text', 'max' => 0, 'opts' => null, 'dateCol' => false];
        if ($isBd) { $d['kind'] = 'date'; $d['dateCol'] = (bool)preg_match('/^(date|timestamp)/', $t); }
        elseif ($lc === 'voting_status') { $d['kind'] = 'select'; $d['opts'] = [['', '—'], ['Y', 'SPG'], ['N', 'MFA'], ['U', 'Undecided']]; }
        elseif (in_array($lc, ['sex', 'gender'], true)) { $d['kind'] = 'select'; $d['opts'] = [['', '—'], ['MALE', 'Male'], ['FEMALE', 'Female']]; }
        elseif (preg_match('/^enum\((.*)\)$/i', $raw, $m)) {
            $d['kind'] = 'select'; $d['opts'] = $d['null'] ? [['', '—']] : [];
            foreach (str_getcsv($m[1], ',', "'") as $o) $d['opts'][] = [$o, $o];
        }
        elseif (preg_match('/^tinyint/', $t) && (preg_match('/^tinyint\(1\)/', $t) || preg_match('/^(is|has)_/', $lc))) {
            $d['kind'] = 'flag'; $d['opts'] = array_merge($d['null'] ? [['', '—']] : [], [['1', 'Yes'], ['0', 'No']]);
        }
        elseif (preg_match('/^(tinyint|smallint|mediumint|int|bigint)/', $t)) $d['kind'] = 'int';
        elseif (preg_match('/^(decimal|float|double)/', $t)) $d['kind'] = 'num';
        elseif ($t === 'date') { $d['kind'] = 'date'; $d['dateCol'] = true; }
        elseif (strpos($t, 'text') !== false) $d['kind'] = 'long';
        elseif (preg_match('/^(var)?char\((\d+)\)/', $t, $m)) { $d['max'] = (int)$m[2]; if ($d['max'] > 200) $d['kind'] = 'long'; }
        $defs[$want[$f][0]] = $d;
    }
    ksort($defs);
    return $defs = array_values($defs);
}
// A stored value as the form shows it (dates as YYYY-MM-DD)
function mcl_formValue(array $d, $v): string {
    $v = $v === null ? '' : trim((string)$v);
    if ($d['kind'] === 'date') {
        if ($v === '' || strpos($v, '0000') === 0) return '';
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : '';
    }
    return $v;
}
/* Admin password for Edit info → Update.
   An admin types their own password; an encoder needs any active admin's password.
   5 wrong tries → locked for 5 minutes (per session). */
function mcl_adminPwOk(string $pw, string $role, $uid): bool {
    if ($pw === '' || !function_exists('getDB')) return false;
    $db = getDB();
    if ($role === 'admin') {
        $st = $db->prepare("SELECT password FROM users WHERE id = ? AND role = 'admin' AND is_active = 1");
        $st->execute([$uid]);
    } else {
        $st = $db->query("SELECT password FROM users WHERE role = 'admin' AND is_active = 1");
    }
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $hash) {
        if ($hash && password_verify($pw, (string)$hash)) return true;
    }
    return false;
}
// Call BEFORE session_write_close(). Stops the request with a JSON error when the password is wrong.
function mcl_requireAdminPw(string $role, $uid): void {
    $lock = $_SESSION['mcl_pw_fail'] ?? [0, 0];
    if ($lock[0] >= 5 && time() - $lock[1] < 300) {
        session_write_close();
        mcl_out(['ok' => false, 'pw' => true, 'msg' => 'Too many wrong passwords. Try again in ' . ceil((300 - (time() - $lock[1])) / 60) . ' min.'], 429);
    }
    try { $ok = mcl_adminPwOk((string)($_POST['pw'] ?? ''), $role, $uid); }
    catch (Throwable $e) { error_log('mcl pw: ' . $e->getMessage()); session_write_close(); mcl_out(['ok' => false, 'pw' => true, 'msg' => 'Could not check the password. Please try again.'], 500); }
    if (!$ok) {
        $lock = ($lock[0] >= 5) ? [1, time()] : [$lock[0] + 1, time()];
        $_SESSION['mcl_pw_fail'] = $lock;
        session_write_close();
        error_log('mcl edit: wrong admin password from user ' . $uid);
        mcl_out(['ok' => false, 'pw' => true, 'msg' => ($_POST['pw'] ?? '') === '' ? 'Type the admin password.' : 'Wrong admin password.' . ($lock[0] >= 3 ? ' ' . (5 - $lock[0]) . ' tries left.' : '')], 403);
    }
    unset($_SESSION['mcl_pw_fail']);
}
function mcl_loadRow(PDO $db, string $pid): ?array {
    $cols = mcl_cols($db, MCL_TABLE);
    $pk = mcl_pick($cols, MCL_PK_CANDS) ?? array_values($cols)[0];
    $st = $db->prepare('SELECT * FROM ' . mcl_q(MCL_TABLE) . ' WHERE ' . mcl_q($pk) . ' = ? LIMIT 1');
    $st->execute([$pid]);
    return $st->fetch() ?: null;
}