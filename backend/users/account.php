<?php

//Access and display own login session in navbar.

require_once __DIR__ . '/../../includes/config.php';

$pdo = getDB();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Not authorized');
}

$userId = (int) $_SESSION['user_id'];

$pdo->exec("SET time_zone = '+08:00'");
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    echo '<div class="p-4 text-danger text-center"><i class="bi bi-person-x fs-3 d-block mb-2"></i>User not found.</div>';
    exit;
}

// Last login + device name now sourced from user_sessions (most recent session for this user)
// user_sessions is only used for the device_key (main vs clone check)
// No more user_sessions: every logged-in user sees their own role bar.
$isCloneSession = false;

// Everything else comes from the users table
$lastLogin     = $user['login_time'] ?? null;
$sessCreatedAt = $user['created_at']    ?? null;
$sessAddress   = $user['address']       ?? null;
$sessCellphone = $user['cellphone_no']  ?? null;
$sessImage     = $user['profile_image'] ?? null;

$cleanImage = !empty($sessImage) ? ltrim($sessImage, '/') : '';
$imgSrc     = $cleanImage ? '/assets/account-img/' . $cleanImage : '';

$fullName    = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
$displayName = $fullName !== '' ? $fullName : $user['username'];
$initials    = strtoupper(substr($displayName, 0, 2));

$roleLabel = match ($user['role']) {
    'admin'   => 'Administrator',
    'encoder' => 'Encoder',
    'viewer'  => 'Viewer',
    default   => ucfirst($user['role']),
};

$isActive = (bool) $user['is_active'];
?>

<style>
.acp-wrap { font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #fff; overflow: hidden; }

/* ── Header ── */
.acp-header { display: flex; align-items: center; gap: 12px; padding: 12px 14px; background: #f8fafc; border-bottom: 1px solid #f1f5f9; }
.acp-avatar { width: 46px; height: 46px; border-radius: 50%; overflow: hidden; flex-shrink: 0; background: transparent; color: #94a3b8; font-size: 1.4rem; display: flex; align-items: center; justify-content: center; border: 2px solid #e2e8f0; position: relative; }
.acp-avatar:hover { border-color: #0073ea; }
.acp-avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
.acp-name  { font-size: .9rem; font-weight: 700; color: #1a1d23; line-height: 1.2; }
.acp-uname { font-size: .72rem; color: #94a3b8; margin-top: 2px; }
.acp-status { display: inline-flex; align-items: center; gap: 4px; font-size: .65rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; margin-top: 3px; color: #16a34a; }
.acp-status-dot { width: 7px; height: 7px; border-radius: 50%; background: #22c55e; }
.acp-status.inactive { color: #9ca3af; }
.acp-status.inactive .acp-status-dot { background: #9ca3af; }

.acp-upload-btn { position: absolute; inset: 0; width: 100%; height: 100%; border-radius: 50%; background: rgba(0, 0, 0, 0); border: none; color: #fff; font-size: 1rem; display: flex; align-items: center; justify-content: center; cursor: pointer; padding: 0; opacity: 0; transition: background .15s, opacity .15s; }
.acp-avatar:hover .acp-upload-btn { background: rgba(0, 0, 0, .45); opacity: 1; }

/* ── Role bar ── */
.acp-role-bar { display: flex; align-items: center; justify-content: space-between; padding: 7px 14px; background: #e0edfd; }
.acp-role-label { font-size: .62rem; font-weight: 700; color: #235daf; text-transform: uppercase; letter-spacing: .1em; }
.acp-role-badge { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; padding: 2px 10px; border-radius: 20px; }
.acp-role-admin   { background: #fee2e2; color: #b91c1c; }
.acp-role-encoder { background: #dbeafe; color: #1e40af; }
.acp-role-viewer  { background: #f3f4f6; color: #374151; }

/* ── Info rows ── */
.acp-row { display: flex; align-items: flex-start; gap: 10px; padding: 9px 14px; border-bottom: 1px solid #f1f5f9; transition: background .1s; }
.acp-row:last-child { border-bottom: none; }
.acp-row:hover { background: #f8faff; }
.acp-row i { font-size: .82rem; color: #b91c1c; flex-shrink: 0; margin-top: 3px; }
.acp-row-label { font-size: .58rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: .1em; line-height: 1; }
.acp-row-value { font-size: .8rem; font-weight: 600; color: #1a1d23; margin-top: 3px; line-height: 1.3; word-break: break-word; }
.acp-row-value.muted { color: #cbd5e1; font-style: italic; font-weight: 400; }
</style>

<div class="acp-wrap">

    <!-- Header -->
    <div class="acp-header">
        <div class="acp-avatar">
            <?php if (!empty($cleanImage)): ?>
                <img src="<?= htmlspecialchars($imgSrc) ?>"
                     alt="<?= htmlspecialchars($displayName) ?>"
                     onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <span style="display:none;"><?= htmlspecialchars($initials) ?></span>
            <?php else: ?>
                <span><?= htmlspecialchars($initials) ?></span>
            <?php endif; ?>

            <button type="button" id="acpUploadBtn" title="Change photo" class="acp-upload-btn">
                <i class="bi bi-camera-fill"></i>
            </button>
            <input type="file" id="acpUploadInput" accept="image/jpeg,image/png,image/webp" style="display:none;">
        </div>
        <div>
            <div class="acp-name"><?= htmlspecialchars(strtoupper($displayName)) ?></div>
            <div class="acp-status <?= $isActive ? 'active' : 'inactive' ?>">
                <span class="acp-status-dot"></span>
                <?= $isActive ? 'Active' : 'Inactive' ?>
            </div>
        </div>
    </div>

    <!-- Role bar -->
    <?php if (!$isCloneSession): ?>
        <!-- Role bar -->
        <div class="acp-role-bar">
            <span class="acp-role-label">Access Level</span>
            <span class="acp-role-badge <?= match($user['role']) {
                'admin'   => 'acp-role-admin',
                'encoder' => 'acp-role-encoder',
                default   => 'acp-role-viewer',
            } ?>"><?= htmlspecialchars($roleLabel) ?></span>
        </div>
    <?php endif; ?>
    
    <!-- Info rows -->
    <?php if (!empty($sessAddress)): ?>
    <div class="acp-row">
        <i class="bi bi-geo-alt-fill"></i>
        <div>
            <div class="acp-row-label">Address</div>
            <div class="acp-row-value"><?= htmlspecialchars($sessAddress) ?></div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($sessCellphone)): ?>
    <div class="acp-row">
        <i class="bi bi-telephone-fill"></i>
        <div>
            <div class="acp-row-label">Cellphone</div>
            <div class="acp-row-value"><?= htmlspecialchars($sessCellphone) ?></div>
        </div>
    </div>
    <?php endif; ?>

    <div class="acp-row">
        <i class="bi bi-clock-history"></i>
        <div>
            <div class="acp-row-label">Login Time</div>
            <div class="acp-row-value <?= empty($lastLogin) ? 'muted' : '' ?>">
                <?= $lastLogin ? date('M j, Y · g:i A', strtotime($lastLogin)) : 'Never' ?>
            </div>
        </div>
    </div>

    <div class="acp-row">
        <i class="bi bi-calendar-plus"></i>
        <div>
            <div class="acp-row-label">Member Since</div>
            <div class="acp-row-value <?= empty($sessCreatedAt) ? 'muted' : '' ?>">
                <?= $sessCreatedAt ? date('M j, Y', strtotime($sessCreatedAt)) : '—' ?>
            </div>
        </div>
    </div>
</div>

<script>
document.getElementById('acpUploadBtn').addEventListener('click', function(){
    document.getElementById('acpUploadInput').click();
});
document.getElementById('acpUploadInput').addEventListener('change', function(){
    if (!this.files.length) return;
    var fd = new FormData();
    fd.append('profile_image', this.files[0]);
    fetch('/backend/users/upload_avatar.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                location.reload();
            } else {
                Swal.fire({ icon: 'error', title: 'Upload Failed', text: data.error || 'Something went wrong.', width: '320px' });
            }
        })
        .catch(() => {
            Swal.fire({ icon: 'error', title: 'Network Error', text: 'Could not reach the server.', width: '320px' });
        });
});
</script>

<script>
function escAttr(s){
    return (s || '').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}
</script>