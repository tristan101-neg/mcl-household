<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ?fields=1 and ?saveall=1 — see inc/edit_helpers.php */
if (isset($_GET['fields']) || isset($_GET['saveall'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $role = $_SESSION['role'] ?? '';
    $uid  = $_SESSION['user_id'] ?? '?';
    if (!in_array($role, MCL_EDIT_ROLES, true)) { session_write_close(); mcl_out(['ok' => false, 'msg' => 'Your account cannot edit MCL Cares records.'], 403); }
    if (isset($_GET['saveall'])) mcl_requireAdminPw($role, $uid);
    session_write_close();
    $pid = trim((string)($_GET['pid'] ?? $_POST['pid'] ?? ''));
    if ($pid === '') mcl_out(['ok' => false, 'msg' => 'No record was chosen.'], 400);
    try {
        $db = mclDB();
        $cols = mcl_cols($db, MCL_TABLE);
        $pk = mcl_pick($cols, MCL_PK_CANDS) ?? array_values($cols)[0];
        $row = mcl_loadRow($db, $pid);
        if (!$row) mcl_out(['ok' => false, 'msg' => 'This record was not found. It may have been deleted.'], 404);
        $defs = mcl_fieldDefs($db);

        if (isset($_GET['fields'])) {
            $p = mcl_person($row, $cols);
            // Name above the photo: from the same columns as the name boxes (LAST, FIRST MIDDLE EXT).
            // Only when first and last name are both empty: the saved full name.
            $np = [];
            foreach (['Last Name', 'First Name', 'Middle Name', 'Name Ext'] as $lb) {
                $col = mcl_pick($cols, MCL_FORM[$lb]);
                $np[$lb] = $col === null ? '' : trim((string)($row[$col] ?? ''));
            }
            if ($np['Last Name'] !== '' || $np['First Name'] !== '')
                $p['name'] = trim(preg_replace('/\s+/', ' ', $np['Last Name'] . ', ' . $np['First Name'] . ' ' . $np['Middle Name'] . ' ' . $np['Name Ext']), ' ,');
            $out = [];
            foreach ($defs as $d) { $d['value'] = mcl_formValue($d, $row[$d['col']] ?? null); $out[] = $d; }
            mcl_out(['ok' => true, 'person' => ['id' => $p['id'], 'name' => $p['name'], 'photos' => $p['photos'], 'photoAlt' => $p['photoAlt']],
                     'fields' => $out, 'photo' => mcl_pick($cols, MCL_PIC_CANDS) !== null && mcl_picWritable()]);
        }

        // ── Save ──
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest')
            mcl_out(['ok' => false, 'msg' => 'Invalid request.'], 400);
        $in = json_decode((string)($_POST['f'] ?? ''), true);
        if (!is_array($in)) $in = [];                                                // photo-only update: password checked, nothing else
        $byCol = [];
        foreach ($defs as $d) $byCol[$d['col']] = $d;

        $set = []; $args = []; $labels = []; $bdChanged = null;
        foreach ($in as $col => $val) {
            if (!isset($byCol[$col])) continue;                                        // only known, editable columns
            $d = $byCol[$col];
            $val = trim(str_replace("\r\n", "\n", (string)$val));
            if ($val === mcl_formValue($d, $row[$col] ?? null)) continue;            // unchanged
            $bad = fn($m) => mcl_out(['ok' => false, 'msg' => $d['label'] . ': ' . $m], 400);
            $store = $val;
            switch ($d['kind']) {
                case 'date':
                    if ($val === '') { $store = $d['null'] ? null : ''; break; }
                    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $val, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $val > date('Y-m-d') || $val < '1900-01-01')
                        $bad('please enter a valid date (not in the future).');
                    $old = trim((string)($row[$col] ?? ''));
                    $store = $d['dateCol'] ? $val : (strpos($old, '/') !== false ? date('m/d/Y', strtotime($val)) : $val);
                    if (in_array(strtolower($col), MCL_BD_CANDS, true)) $bdChanged = $val;
                    break;
                case 'select': case 'flag':
                    $ok = false;
                    foreach ($d['opts'] as $o) if ((string)$o[0] === $val) $ok = true;
                    if (!$ok) $bad('please choose one of the listed values.');
                    if ($val === '') $store = $d['null'] ? null : '';
                    break;
                case 'int':
                    if ($val === '') { $store = $d['null'] ? null : 0; break; }
                    if (!preg_match('/^-?\d{1,18}$/', $val)) $bad('please enter a whole number.');
                    $store = (int)$val;
                    break;
                case 'num':
                    if ($val === '') { $store = $d['null'] ? null : 0; break; }
                    if (!is_numeric($val)) $bad('please enter a number.');
                    break;
                default:
                    if ($d['max'] && mb_strlen($val) > $d['max']) $bad('too long (max ' . $d['max'] . ' characters).');
                    if (mb_strlen($val) > 5000) $bad('too long.');
                    if ($val === '' && $d['null']) $store = null;
            }
            $set[] = mcl_q($col) . ' = ?'; $args[] = $store; $labels[] = $d['label'];
        }
        // Birthday changed → keep Age in step (Age itself is not in the form)
        $ageCol = mcl_pick($cols, ['age']);
        if ($bdChanged && $ageCol && !isset($byCol[$ageCol]) && !mcl_isGenerated($db, $ageCol)) {
            $set[] = mcl_q($ageCol) . ' = ?'; $args[] = (new DateTime($bdChanged))->diff(new DateTime('today'))->y;
        }
        // A name part changed → rebuild the full name (LAST, FIRST MIDDLE EXT), which search and the lists use
        $fullCol = mcl_pick($cols, ['fullname', 'full_name', 'name']);
        if ($fullCol && !isset($byCol[$fullCol]) && !mcl_isGenerated($db, $fullCol)) {
            $part = []; $nameChanged = false;
            foreach (['Last Name', 'First Name', 'Middle Name', 'Name Ext'] as $lb) {
                $col = mcl_pick($cols, MCL_FORM[$lb]);
                $part[$lb] = $col === null ? '' : trim((string)($row[$col] ?? ''));
                if ($col !== null && in_array($lb, $labels, true)) { $part[$lb] = trim((string)$in[$col]); $nameChanged = true; }
            }
            if ($nameChanged) {
                if ($part['Last Name'] === '' || $part['First Name'] === '')
                    mcl_out(['ok' => false, 'msg' => 'Please fill in both the first name and the last name.'], 400);
                $set[] = mcl_q($fullCol) . ' = ?';
                $args[] = trim(preg_replace('/\s+/', ' ', $part['Last Name'] . ', ' . $part['First Name'] . ' ' . $part['Middle Name'] . ' ' . $part['Name Ext']));
            }
        }
        if (!$set) mcl_out(['ok' => true, 'changed' => [], 'msg' => 'No changes.']);

        $args[] = $pid;
        $db->prepare('UPDATE ' . mcl_q(MCL_TABLE) . ' SET ' . implode(', ', $set) . ' WHERE ' . mcl_q($pk) . ' = ?')->execute($args);
        error_log('mcl edit-all: user ' . $uid . ' changed ' . implode(', ', $labels) . ' of ' . MCL_TABLE . ' ' . $pk . '=' . $pid);
        mcl_out(['ok' => true, 'changed' => $labels, 'msg' => 'Saved.']);
    } catch (Throwable $e) {
        error_log('mcl edit-all: ' . $e->getMessage());
        mcl_out(['ok' => false, 'msg' => 'Could not save. Please try again.'], 500);
    }
}