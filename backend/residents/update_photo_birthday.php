<?php
/* Update photo / birthday / ID type / ID number / remarks for one person.
   Always answers with JSON — any PHP warning, notice or exception is
   caught and returned as { success:false, message:"..." } so the page
   can show the real reason instead of a generic "Network error". */

ob_start();                                   // swallow any stray output (BOM, notices, echo in includes)
session_start();

function respond(array $payload, int $code = 200): void {
    while (ob_get_level()) ob_end_clean();    // drop anything printed before the JSON
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Warnings / notices become exceptions so they end up in the JSON message
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
    require_once __DIR__ . '/../../includes/config.php';
    require_once __DIR__ . '/../audit/AuditLogger.php';

    $canEdit = in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true);
    if (!$canEdit) {
        respond(['success' => false, 'message' => 'Not authorized.'], 403);
    }

    // A file bigger than post_max_size empties $_POST and $_FILES completely
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        respond(['success' => false, 'message' => 'The upload is too large for the server (post_max_size = ' . ini_get('post_max_size') . ').']);
    }

    $id       = (int)($_POST['id'] ?? 0);
    $birthday = trim($_POST['birthday'] ?? '');
    $remarks  = trim($_POST['remarks'] ?? '');
    $idType   = mb_strtoupper(trim($_POST['id_type'] ?? ''));
    $resId    = mb_strtoupper(trim($_POST['res_id']  ?? ''));

    if (!$id) {
        respond(['success' => false, 'message' => 'Missing resident ID.']);
    }
    if ($birthday === '') {
        respond(['success' => false, 'message' => 'Birthday is required.']);
    }

    // <input type="date"> sends YYYY-MM-DD; reject anything else
    $dob = DateTime::createFromFormat('!Y-m-d', $birthday);
    if (!$dob || $dob->format('Y-m-d') !== $birthday) {
        respond(['success' => false, 'message' => 'Invalid birthday. Use the date picker (YYYY-MM-DD).']);
    }
    if ($dob > new DateTime('today')) {
        respond(['success' => false, 'message' => 'Birthday cannot be in the future.']);
    }

    if (mb_strlen($idType) > 100 || mb_strlen($resId) > 50) {
        respond(['success' => false, 'message' => 'ID Type or ID Number is too long.']);
    }

    // Columns are nullable: store NULL instead of an empty string
    $idType = $idType === '' ? null : $idType;
    $resId  = $resId  === '' ? null : $resId;

    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    /* ── Logged-in user, confirmed against the users table ── */
    $uStmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
    $uStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
    $logUserId = (int)$uStmt->fetchColumn();
    if (!$logUserId) {
        respond(['success' => false, 'message' => 'Session expired. Please log in again.'], 401);
    }
    session_write_close();                    // release the session lock early
    $audit = new AuditLogger($db, $logUserId);

    // Verify the person exists first (also fetch OLD values for the audit log)
    $stmt = $db->prepare("SELECT id, birthday, profile_image, remarks, id_type, res_id FROM persons WHERE id = ?");
    $stmt->execute([$id]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$person) {
        respond(['success' => false, 'message' => 'Record not found.']);
    }

    $newImageName = $person['profile_image'];  // keep existing unless a new one is uploaded
    $destDir      = __DIR__ . '/../../assets/res-img/';
    $oldToRemove  = null;

    /* ── Optional photo upload ── */
    $file = $_FILES['profile_image'] ?? null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {

        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE   => 'The photo is larger than the server allows (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').',
            UPLOAD_ERR_FORM_SIZE  => 'The photo is too large.',
            UPLOAD_ERR_PARTIAL    => 'The photo was only partly uploaded. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server error: missing temporary folder.',
            UPLOAD_ERR_CANT_WRITE => 'Server error: could not write the photo to disk.',
            UPLOAD_ERR_EXTENSION  => 'Server error: a PHP extension stopped the upload.',
        ];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            respond(['success' => false, 'message' => $uploadErrors[$file['error']] ?? 'Photo upload failed.']);
        }
        if ($file['size'] > 5 * 1024 * 1024) {
            respond(['success' => false, 'message' => 'File exceeds 5MB limit.']);
        }

        // Detect the real type (works even when the fileinfo extension is missing)
        $mime = '';
        if (function_exists('finfo_open')) {
            $fi   = finfo_open(FILEINFO_MIME_TYPE);
            $mime = (string)finfo_file($fi, $file['tmp_name']);
            finfo_close($fi);
        } elseif (function_exists('mime_content_type')) {
            $mime = (string)mime_content_type($file['tmp_name']);
        } else {
            $info = @getimagesize($file['tmp_name']);
            $mime = $info['mime'] ?? '';
        }

        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($allowed[$mime])) {
            respond(['success' => false, 'message' => 'Invalid file type. Use JPG, PNG or WEBP.']);
        }

        if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
            respond(['success' => false, 'message' => 'Server error: the photo folder does not exist and could not be created.']);
        }
        if (!is_writable($destDir)) {
            respond(['success' => false, 'message' => 'Server error: the photo folder is not writable.']);
        }

        $newImageName = 'res_' . $id . '_' . time() . '.' . $allowed[$mime];
        if (!move_uploaded_file($file['tmp_name'], $destDir . $newImageName)) {
            respond(['success' => false, 'message' => 'Failed to save uploaded photo.']);
        }

        // Remove the old file only AFTER the database update succeeds
        if ($person['profile_image'] && $person['profile_image'] !== $newImageName) {
            $oldToRemove = $destDir . basename($person['profile_image']);
        }
    }

    /* ── Update DB ── */
    try {
        $db->prepare("
            UPDATE persons
            SET birthday = ?, profile_image = ?, remarks = ?, id_type = ?, res_id = ?
            WHERE id = ?
        ")->execute([$birthday, $newImageName, $remarks, $idType, $resId, $id]);
    } catch (Throwable $e) {
        // Don't leave an orphan file behind when the update fails
        if ($newImageName !== $person['profile_image'] && is_file($destDir . $newImageName)) {
            @unlink($destDir . $newImageName);
        }
        throw $e;
    }

    if ($oldToRemove && is_file($oldToRemove)) @unlink($oldToRemove);

    /* ── AUDIT LOG: only fields that changed (never blocks the save) ── */
    $oldBirthday = $person['birthday'];
    if ($oldBirthday && strtotime($oldBirthday)) {
        $oldBirthday = date('Y-m-d', strtotime($oldBirthday));   // normalize old format for comparison
    }

    $oldVals = [
        'birthday'      => $oldBirthday,
        'profile_image' => $person['profile_image'],
        'remarks'       => $person['remarks'],
        'id_type'       => $person['id_type'],
        'res_id'        => $person['res_id'],
    ];
    $newVals = [
        'birthday'      => $birthday,
        'profile_image' => $newImageName,
        'remarks'       => $remarks,
        'id_type'       => $idType,
        'res_id'        => $resId,
    ];

    $oldLog = [];
    $newLog = [];
    foreach ($newVals as $field => $newVal) {
        // (string) cast: NULL and '' are treated as unchanged
        if ((string)$oldVals[$field] !== (string)$newVal) {
            $oldLog[$field] = $oldVals[$field];
            $newLog[$field] = $newVal;
        }
    }

    if ($newLog) {
        try {
            $audit->logUpdate('persons', $id, $oldLog, $newLog);
        } catch (Throwable $e) {
            error_log('Audit logUpdate failed: ' . $e->getMessage());
        }
    }

    respond([
        'success' => true,
        'data' => [
            'id'            => $id,
            'birthday'      => $birthday,
            'profile_image' => $newImageName,
            'age'           => $dob->diff(new DateTime('today'))->y,
            'remarks'       => $remarks,
            'id_type'       => $idType,
            'res_id'        => $resId,
        ]
    ]);

} catch (Throwable $e) {
    error_log('update_photo_birthday: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    respond(['success' => false, 'message' => 'Server error: ' . $e->getMessage()], 500);
}