<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ── Edit birthday / remarks / photo: POST ?save=1  pid, birthday (YYYY-MM-DD), remarks, image (file) ──
   Encoder / admin only. Only the fields that were sent are changed.
   A new photo is saved as a NEW file in the ID picture folder and the record points to it.
   The old file is then deleted, but only when no other record in the master list still uses it. */
if (isset($_GET['save'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $role = $_SESSION['role'] ?? '';
    $uid  = $_SESSION['user_id'] ?? '?';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
        session_write_close(); mcl_out(['ok' => false, 'msg' => 'Invalid request.'], 400); }
    if (!in_array($role, MCL_EDIT_ROLES, true)) {
        session_write_close(); mcl_out(['ok' => false, 'msg' => 'Your account cannot edit MCL Cares records.'], 403); }
    mcl_requireAdminPw($role, $uid);
    session_write_close();
    $pid = trim((string)($_POST['pid'] ?? ''));
    if ($pid === '') mcl_out(['ok' => false, 'msg' => 'No record was chosen.'], 400);
    $newPic = '';   // file written in this request (removed again if saving fails)
    try {
        $db = mclDB();
        $cols = mcl_cols($db, MCL_TABLE);
        $pk = mcl_pick($cols, MCL_PK_CANDS) ?? array_values($cols)[0];
        $T = mcl_q(MCL_TABLE);
        $st = $db->prepare("SELECT * FROM $T WHERE " . mcl_q($pk) . ' = ? LIMIT 1');
        $st->execute([$pid]);
        $row = $st->fetch();
        if (!$row) mcl_out(['ok' => false, 'msg' => 'This record was not found. It may have been deleted.'], 404);

        $bdCol  = mcl_pick($cols, MCL_BD_CANDS);
        $rmCol  = mcl_pick($cols, MCL_RM_CANDS);
        $ageCol = mcl_pick($cols, ['age']);
        $set = []; $args = []; $what = [];

        if ($bdCol && isset($_POST['birthday']) && ($b = trim((string)$_POST['birthday'])) !== '') {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $b, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
                || $b > date('Y-m-d') || $b < '1900-01-01')
                mcl_out(['ok' => false, 'msg' => 'Please enter a valid birthday (not in the future).'], 400);
            // Keep the column's own format: DATE column → YYYY-MM-DD; text column → as the old value was written
            $type = '';
            foreach ($db->query('SHOW COLUMNS FROM ' . $T) as $c) {
                if (strcasecmp($c['Field'], $bdCol) === 0) { $type = strtolower((string)$c['Type']); break; }
            }
            $old = trim((string)($row[$bdCol] ?? ''));
            $val = (str_starts_with($type, 'date') || str_starts_with($type, 'timestamp')) ? $b
                 : (strpos($old, '/') !== false ? date('m/d/Y', strtotime($b)) : $b);
            $set[] = mcl_q($bdCol) . ' = ?'; $args[] = $val; $what[] = 'birthday';
            if ($ageCol) { $set[] = mcl_q($ageCol) . ' = ?'; $args[] = (new DateTime($b))->diff(new DateTime('today'))->y; }
        }
        if ($rmCol && isset($_POST['remarks'])) {
            $r = trim(str_replace("\r\n", "\n", (string)$_POST['remarks']));
            if (mb_strlen($r) > 2000) mcl_out(['ok' => false, 'msg' => 'Remarks are too long (max 2,000 characters).'], 400);
            $set[] = mcl_q($rmCol) . ' = ?'; $args[] = $r; $what[] = 'remarks';
        }
        // Photo
        $picCol = mcl_pick($cols, MCL_PIC_CANDS);
        $f = $_FILES['image'] ?? null;
        if ($picCol && $f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($f['error'] !== UPLOAD_ERR_OK) {
                $big = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                mcl_out(['ok' => false, 'msg' => $big ? 'The photo is too large.' : 'The photo was not received. Please try again.'], 400);
            }
            if ($f['size'] > 10 * 1024 * 1024) mcl_out(['ok' => false, 'msg' => 'The photo is too large (max 10 MB).'], 400);
            $info  = @getimagesize($f['tmp_name']);
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            if (!$info || !isset($types[$info[2]])) mcl_out(['ok' => false, 'msg' => 'Please choose a JPG, PNG or WEBP photo.'], 400);
            if (!mcl_picWritable()) mcl_out(['ok' => false, 'msg' => 'Photos cannot be saved on this server (the ID picture folder is not writable).'], 500);

            $base = 'mcl_' . preg_replace('/[^A-Za-z0-9_-]/', '', $pid) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
            // Re-save through GD (max 1024 px, JPG): strips anything hidden in the file; else keep the original
            if (function_exists('imagecreatefromstring') && $info[0] > 0 && $info[1] > 0
                && ($src = @imagecreatefromstring((string)file_get_contents($f['tmp_name'])))) {
                $k = min(1, 1024 / max($info[0], $info[1]));
                $w = max(1, (int)round($info[0] * $k)); $h = max(1, (int)round($info[1] * $k));
                $dst = imagecreatetruecolor($w, $h);
                imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
                if (imagejpeg($dst, SC_ID_PIC_DIR . $base . '.jpg', 85)) $newPic = $base . '.jpg';
                imagedestroy($src); imagedestroy($dst);
            }
            if ($newPic === '') {
                $newPic = $base . '.' . $types[$info[2]];
                if (!move_uploaded_file($f['tmp_name'], SC_ID_PIC_DIR . $newPic)) { $newPic = ''; mcl_out(['ok' => false, 'msg' => 'Could not save the photo on the server.'], 500); }
            }
            @chmod(SC_ID_PIC_DIR . $newPic, 0644);
            $set[] = mcl_q($picCol) . ' = ?'; $args[] = $newPic; $what[] = 'photo';
        }

        if (!$set) mcl_out(['ok' => false, 'msg' => 'Nothing to save.'], 400);

        $args[] = $pid;
        $db->prepare("UPDATE $T SET " . implode(', ', $set) . ' WHERE ' . mcl_q($pk) . ' = ?')->execute($args);
        error_log('mcl edit: user ' . $uid . ' changed ' . implode(' + ', $what) . ' of ' . MCL_TABLE . ' ' . $pk . '=' . $pid);

        // Old photo: delete the file when no other record points to it any more
        if ($newPic !== '' && $picCol) {
            $oldPic = basename(trim((string)($row[$picCol] ?? '')));
            if ($oldPic !== '' && $oldPic !== $newPic && preg_match('/^[\w\-. ]+\.(jpe?g|png|gif|webp)$/i', $oldPic)) {
                try {
                    $c = $db->prepare("SELECT COUNT(*) FROM $T WHERE " . mcl_q($picCol) . ' = ? AND ' . mcl_q($pk) . ' <> ?');
                    $c->execute([$oldPic, $pid]);
                    $stillUsed = (int)$c->fetchColumn() > 0;
                    // also when it was saved with a folder in front (e.g. "id-picture/123.jpg")
                    if (!$stillUsed) {
                        $c = $db->prepare("SELECT COUNT(*) FROM $T WHERE " . mcl_q($picCol) . ' LIKE ? AND ' . mcl_q($pk) . ' <> ?');
                        $c->execute(['%/' . addcslashes($oldPic, '%_\\'), $pid]);
                        $stillUsed = (int)$c->fetchColumn() > 0;
                    }
                    if ($stillUsed) {
                        error_log('mcl edit: old photo ' . $oldPic . ' kept (another record uses it)');
                    } elseif (is_file(SC_ID_PIC_DIR . $oldPic)) {
                        if (@unlink(SC_ID_PIC_DIR . $oldPic)) error_log('mcl edit: old photo ' . $oldPic . ' deleted');
                        else error_log('mcl edit: old photo ' . $oldPic . ' could not be deleted');
                    }
                } catch (Throwable $e) {
                    error_log('mcl edit: old photo check failed: ' . $e->getMessage());   // the new photo is saved either way
                }
            }
        }
        mcl_out(['ok' => true, 'msg' => 'Saved.']);
    } catch (Throwable $e) {
        if ($newPic !== '' && is_file(SC_ID_PIC_DIR . $newPic)) @unlink(SC_ID_PIC_DIR . $newPic);   // record not changed: drop the new file
        error_log('mcl save: ' . $e->getMessage());
        mcl_out(['ok' => false, 'msg' => 'Could not save. Please try again.'], 500);
    }
}
