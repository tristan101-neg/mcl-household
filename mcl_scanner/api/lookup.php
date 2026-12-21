<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ── QR / code lookup: ?lookup=<scanned text>  or  ?lookup=&pid=<id> ─── */
if (isset($_GET['lookup'])) {
    session_write_close();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $pid  = trim((string)($_GET['pid'] ?? ''));
    $code = trim((string)$_GET['lookup']);
    if (preg_match('~[?&](?:id|code|qr|mcl_id|res|res_id)=([^&#]+)~i', $code, $m)) $code = urldecode($m[1]);   // QR holding a link
    $code = trim($code);
    if ($pid !== '') $code = $pid;
    if ($code === '' || strlen($code) > 120) { echo mcl_json(['ok' => false, 'msg' => 'This QR code is empty or not readable.']); exit; }

    try {
        $db = mclDB();
        $cols = mcl_cols($db, MCL_TABLE);
        $pk = mcl_pick($cols, MCL_PK_CANDS) ?? array_values($cols)[0];
        $T = mcl_q(MCL_TABLE);
        $row = null;
        if ($pid !== '') {
            $st = $db->prepare("SELECT * FROM $T WHERE " . mcl_q($pk) . ' = ? LIMIT 1');
            $st->execute([$pid]);
            $row = $st->fetch() ?: null;
        } else {
            foreach (MCL_CODE_CANDS as $c) {
                if (!isset($cols[$c])) continue;
                $st = $db->prepare("SELECT * FROM $T WHERE TRIM(" . mcl_q($cols[$c]) . ') = ? LIMIT 1');
                $st->execute([$code]);
                if ($row = $st->fetch() ?: null) break;
            }
            if (!$row && ctype_digit($code)) {
                $st = $db->prepare("SELECT * FROM $T WHERE " . mcl_q($pk) . ' = ? LIMIT 1');
                $st->execute([$code]);
                $row = $st->fetch() ?: null;
            }
        }
        if (!$row) { echo mcl_json(['ok' => false, 'code' => $code, 'msg' => 'No MCL Cares record matches this code.']); exit; }

        $person = mcl_person($row, $cols);

        // Household / family members, when the table has a household column
        $household = null;
        $hhCol = mcl_pick($cols, MCL_HH_CANDS);
        if ($hhCol && trim((string)($row[$hhCol] ?? '')) !== '') {
            $st = $db->prepare("SELECT * FROM $T WHERE " . mcl_q($hhCol) . ' = ? LIMIT 40');
            $st->execute([$row[$hhCol]]);
            $members = [];
            $relCol = mcl_pick($cols, ['relationship', 'relation', 'position']);
            $headCol = mcl_pick($cols, ['is_head', 'household_head', 'head']);
            foreach ($st->fetchAll() as $m) {
                $mp = mcl_person($m, $cols);
                $isHead = ($headCol && in_array(strtoupper(trim((string)$m[$headCol])), ['1', 'Y', 'YES', 'TRUE'], true))
                       || ($relCol && preg_match('/head/i', (string)$m[$relCol]));
                $members[] = ['id' => $mp['id'], 'name' => $mp['name'], 'age' => $mp['age'], 'rel' => $mp['rel'] ?: $mp['status'], 'head' => (bool)$isHead, 'me' => $mp['id'] === $person['id']];
            }
            usort($members, fn($a, $b) => [$b['head'], $a['name']] <=> [$a['head'], $b['name']]);
            $household = ['id' => (string)$row[$hhCol], 'head' => '', 'members' => $members];
        }

        // Assistance: any table in the MCL database that looks like assistance records
        // and links to this person by id (or by full name). null = no such table → section hidden.
        $assist = null;
        try {
            foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM) as $t) {
                $tn = $t[0];
                if (!preg_match('/assist|benefit|releas|payout|aid/i', $tn) || strcasecmp($tn, MCL_TABLE) === 0) continue;
                $ac = mcl_cols($db, $tn);
                $link = mcl_pick($ac, ['citizen_id', 'master_id', 'cml_id', 'citizens_master_list_id', 'voter_id', 'beneficiary_id', 'person_id', 'member_id', 'resident_id']);
                $nameLink = mcl_pick($ac, ['fullname', 'full_name', 'beneficiary', 'beneficiary_name', 'name']);
                if (!$link && !$nameLink) continue;
                $prog = mcl_pick($ac, ['program', 'program_name', 'assistance', 'assistance_type', 'type', 'category', 'kind', 'description', 'purpose']);
                $date = mcl_pick($ac, ['date_received', 'date_released', 'release_date', 'received_at', 'released_at', 'date', 'created_at']);
                $amt  = mcl_pick($ac, ['amount', 'amount_received', 'value', 'total', 'cash']);
                if ($link) { $st = $db->prepare('SELECT * FROM ' . mcl_q($tn) . ' WHERE ' . mcl_q($link) . ' = ?' . ($date ? ' ORDER BY ' . mcl_q($date) . ' DESC' : '') . ' LIMIT 30'); $st->execute([$person['id']]); }
                else       { $st = $db->prepare('SELECT * FROM ' . mcl_q($tn) . ' WHERE ' . mcl_q($nameLink) . ' = ?' . ($date ? ' ORDER BY ' . mcl_q($date) . ' DESC' : '') . ' LIMIT 30'); $st->execute([$person['name']]); }
                $assist = $assist ?? [];
                foreach ($st->fetchAll() as $a) {
                    $d = $date ? (string)$a[$date] : '';
                    $assist[] = [
                        'program' => $prog ? (string)$a[$prog] : ucwords(str_replace('_', ' ', $tn)),
                        'date'    => $d !== '' && strtotime($d) ? date('M j, Y', strtotime($d)) : '',
                        'amount'  => ($amt && is_numeric($a[$amt])) ? (float)$a[$amt] : null,
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('mcl assistance: ' . $e->getMessage());
        }

        // What this user may edit (null = no Edit button)
        $edit = null;
        if (in_array($_SESSION['role'] ?? '', MCL_EDIT_ROLES, true)) {
            $edit = ['birthday' => mcl_pick($cols, MCL_BD_CANDS) !== null, 'remarks' => mcl_pick($cols, MCL_RM_CANDS) !== null,
                     'photo' => mcl_pick($cols, MCL_PIC_CANDS) !== null && mcl_picWritable()];
            if (!$edit['birthday'] && !$edit['remarks'] && !$edit['photo']) $edit = null;
        }

        echo mcl_json(['ok' => true, 'code' => $code, 'person' => $person, 'household' => $household, 'assistance' => $assist, 'edit' => $edit]);
    } catch (Throwable $e) {
        error_log('mcl lookup: ' . $e->getMessage());
        echo mcl_json(['ok' => false, 'msg' => 'Could not look up this code. Please try again.']);
    }
    exit;
}
