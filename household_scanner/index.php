<?php
/**
 * household_scanner/index.php  (the household_scanner folder sits next to login.php, in the site root)
 * Mobile QR scanner for the Android app (APK / WebView) and phone browsers.
 * Scans a resident's ID QR (res_id) or person QR (persons.id) from qr.php
 * and shows the resident, their household and the assistance they received.
 */
// Load config FIRST (it may set the session name / cookie path), then start the session,
// the same order as header.php and report.php. Starting the session before config
// opens a different, empty session, so the page thinks you are logged out.
$cfgFound = false;
foreach ([
    __DIR__ . '/../includes/config.php',            // /household_scanner/ next to login.php
    __DIR__ . '/../../includes/config.php',         // /backend/pages/
    rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/') . '/includes/config.php',
] as $cfg) {
    if ($cfg && is_file($cfg)) { require_once $cfg; $cfgFound = true; break; }
}
if (!$cfgFound) {
    http_response_code(500);
    exit('Scanner setup error: includes/config.php was not found. Put the household_scanner folder next to login.php.');
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ── Photos ───────────────────────────────────────────────────────────
   Same sources and order as the Residents page:
   1) voter ID picture (citizens_master_list → office.mclcares.com/assets/img/id-picture/,
      served by this page's own ?img= proxy, like the old qr_scanner/img_proxy.php)
   2) uploaded photo  /assets/res-img/<file>
   3) male / female placeholder  /assets/icon/<sex>.png
   The browser tries each in turn, so a missing file just falls to the next one. */
$ASSET_URL = '/assets';
// Where the Libanan (office) ID pictures live: local folder first, then the office site
const SC_ID_PIC_DIR = '/home/u562908097/domains/mclcares.com/public_html/sub_domain_office/assets/img/id-picture/';
const SC_ID_PIC_URL = 'https://office.mclcares.com/assets/img/id-picture/';

// Voter pictures for several persons at once, matched by name + barangay + town (as add.php / api.php)
function sc_voter_pics(array $people): array {
    $out = [];
    if (!$people || !defined('VOTER_DB_DSN')) return $out;
    $norm   = fn($s) => preg_replace('/\s+/', ' ', strtoupper(trim((string)$s)));
    $isSuf  = fn($w) => (bool)preg_match('/^(JR\.?|SR\.?|II|III|IV|V)$/i', $w);
    $blobOf = fn($f, $m) => preg_replace('/\s+/', '', $norm($f) . $norm($m));
    try {
        $vdb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $vs = $vdb->prepare("SELECT fullname, barangay, municipality, id_picture FROM citizens_master_list
                             WHERE voting_status IN ('Y','N','U') AND fullname LIKE ? AND id_picture IS NOT NULL AND id_picture <> ''");
        $byLast = [];
        foreach ($people as $p) { $l = trim((string)($p['last_name'] ?? '')); if ($l !== '') $byLast[$norm($l)][] = $p; }
        foreach ($byLast as $last => $group) {
            $vs->execute([$last . ',%']);   // fullname is stored as "LAST, First Middle" 
            $voters = $vs->fetchAll();
            foreach ($group as $p) {
                $blob = $blobOf($p['first_name'] ?? '', $p['middle_name'] ?? '');
                $brgy = $norm($p['barangay'] ?? '');
                $mun  = $norm($p['city_municipality'] ?? '');
                foreach ($voters as $v) {
                    if ($norm($v['barangay']) !== $brgy || $norm($v['municipality']) !== $mun) continue;
                    $raw = $norm($v['fullname']);
                    if ($raw === '') continue;
                    if (strpos($raw, ',') !== false) { [$vl, $rest] = array_map('trim', explode(',', $raw, 2)); }
                    else { $t = array_values(array_filter(explode(' ', $raw))); $vl = array_pop($t) ?? ''; $rest = implode(' ', $t); }
                    if ($norm($vl) !== $last) continue;
                    $tok = array_values(array_filter(explode(' ', $rest)));
                    while (count($tok) > 1 && $isSuf(end($tok))) array_pop($tok);
                    $a = $blobOf($tok[0] ?? '', implode(' ', array_slice($tok, 1)));
                    $b = count($tok) >= 2 ? $blobOf($tok[0] . ' ' . $tok[1], implode(' ', array_slice($tok, 2))) : null;
                    if ($blob === $a || ($b !== null && $blob === $b)) { $out[(int)$p['id']] = $v['id_picture']; break; }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('scanner voter pictures: ' . $e->getMessage());
    }
    return $out;
}

// [list of photo URLs to try in order, placeholder]
function sc_photos(array $p, ?string $voterPic, int $size = 160): array {
    global $ASSET_URL;
    $alt = $ASSET_URL . '/icon/' . (strtoupper(trim((string)($p['sex'] ?? ''))) === 'FEMALE' ? 'female' : 'male') . '.png';
    $list = [];
    if ($voterPic) $list[] = '?img=' . rawurlencode(basename($voterPic)) . '&w=' . $size;
    if (!empty($p['profile_image'])) $list[] = $ASSET_URL . '/res-img/' . rawurlencode(basename((string)$p['profile_image']));
    return [$list, $alt];
}

// Must be signed in (the app opens the normal login first)
if (empty($_SESSION['user_id'])) {
    if (isset($_GET['lookup']) || isset($_GET['find'])) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['ok' => false, 'msg' => 'Your session has ended. Please sign in again.']);
        exit;
    }
    // Inside the Android app → the app's own sign-in page
    header('Location: ' . ((($_COOKIE['hh_app'] ?? '') === '1') ? '/household_apk/?expired=1' : '../?login=1'));
    exit;
}

/* ─────────────────────────────────────────────────────────────
   LOOKUP (JSON): ?lookup=<scanned text>
───────────────────────────────────────────────────────────── */
/* ── Voter ID picture proxy: ?img=<file>&w=<px> ─────────────────────── */
if (isset($_GET['img'])) {
    session_write_close();
    $file = basename(trim((string)$_GET['img']));
    if ($file === '' || !preg_match('/^[\w\-. ]+\.(jpe?g|png|gif|webp)$/i', $file)) { http_response_code(400); exit; }
    $data = null;
    if (is_readable(SC_ID_PIC_DIR . $file)) {
        $data = @file_get_contents(SC_ID_PIC_DIR . $file);
    } elseif (function_exists('curl_init')) {
        $ch = curl_init(SC_ID_PIC_URL . rawurlencode($file));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'MCLCares-Scanner/1.0']);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code < 200 || $code >= 300) $data = null;
    }
    if (!$data || !($info = @getimagesizefromstring($data))) { http_response_code(404); exit; }
    $mime = $info['mime'];
    // Shrink big ID photos for the phone (needs GD; otherwise sent as is)
    $w = max(0, min(600, (int)($_GET['w'] ?? 0)));
    if ($w && function_exists('imagecreatefromstring') && $info[0] > $w * 1.3 && ($src = @imagecreatefromstring($data))) {
        $h = (int)round($info[1] * $w / $info[0]);
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start(); imagejpeg($dst, null, 82); $data = ob_get_clean();
        $mime = 'image/jpeg';
        imagedestroy($src); imagedestroy($dst);
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($data));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
}

if (isset($_GET['find'])) {
    // Name search for the "Type code" box: every word must match a name part
    session_write_close();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $q = trim(preg_replace('/\s+/', ' ', str_replace(',', ' ', (string)$_GET['find'])));
    $words = array_slice(array_values(array_filter(explode(' ', $q), 'strlen')), 0, 5);
    if (mb_strlen($q) < 2 || !$words) { echo json_encode(['ok' => true, 'rows' => []]); exit; }
    try {
        $db = getDB();
        $where = []; $args = [];
        foreach ($words as $w) {
            $like = '%' . addcslashes($w, '%_') . '%';
            $where[] = '(last_name LIKE ? OR first_name LIKE ? OR middle_name LIKE ?)';
            array_push($args, $like, $like, $like);
        }
        $st = $db->prepare('SELECT id, last_name, first_name, middle_name, name_ext, birthday, age, relationship, barangay, city_municipality, sex, profile_image
                            FROM persons WHERE ' . implode(' AND ', $where) . ' ORDER BY last_name, first_name LIMIT 30');
        $st->execute($args);
        $rows = [];
        $found = $st->fetchAll(PDO::FETCH_ASSOC);
        $vpics = sc_voter_pics($found);
        foreach ($found as $r) {
            $age = '';
            if (!empty($r['birthday']) && strpos((string)$r['birthday'], '0000') !== 0) {
                try { $age = (string)(new DateTime($r['birthday']))->diff(new DateTime('today'))->y; } catch (Throwable $e) {}
            }
            if ($age === '' && !empty($r['age'])) $age = (string)(int)$r['age'];
            [$ph, $alt] = sc_photos($r, $vpics[(int)$r['id']] ?? null, 96);
            $rows[] = [
                'id'   => (int)$r['id'],
                'photos'   => $ph,
                'photoAlt' => $alt,
                'name' => trim(preg_replace('/\s+/', ' ', ($r['last_name'] ?? '') . ', ' . ($r['first_name'] ?? '') . ' ' . ($r['middle_name'] ?? '') . ' ' . ($r['name_ext'] ?? '')), ' ,'),
                'age'  => $age,
                'rel'  => (string)($r['relationship'] ?? ''),
                'addr' => implode(', ', array_filter([trim((string)($r['barangay'] ?? '')), trim((string)($r['city_municipality'] ?? ''))])),
            ];
        }
        echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('scanner find: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'Search failed. Please try again.']);
    }
    exit;
}

if (isset($_GET['lookup'])) {
    session_write_close();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    $pid  = isset($_GET['pid']) ? (int)$_GET['pid'] : 0;   // switching to another household member
    $code = trim((string)$_GET['lookup']);
    // A QR may hold a full link (…?id=123) — keep the value only
    if (preg_match('~[?&](?:id|res|res_id|code)=([^&#]+)~i', $code, $m)) $code = urldecode($m[1]);
    $code = trim($code);
    if ($pid > 0) $code = (string)$pid;
    if ($code === '' || strlen($code) > 120) {
        echo json_encode(['ok' => false, 'msg' => 'This QR code is empty or not readable.']);
        exit;
    }

    try {
        $db = getDB();
        $cols = [];
        foreach ($db->query('SHOW COLUMNS FROM persons') as $c) $cols[strtolower($c['Field'])] = true;
        $has = fn($c) => isset($cols[$c]);

        // 1) ID number on the card (res_id), 2) the person QR (persons.id)
        $person = null;
        if ($pid > 0) {
            $st = $db->prepare('SELECT * FROM persons WHERE id = ? LIMIT 1');
            $st->execute([$pid]);
            $person = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$person && !$pid && $has('res_id')) {
            $st = $db->prepare('SELECT * FROM persons WHERE TRIM(res_id) = ? LIMIT 1');
            $st->execute([$code]);
            $person = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$person && !$pid && ctype_digit($code)) {
            $st = $db->prepare('SELECT * FROM persons WHERE id = ? LIMIT 1');
            $st->execute([(int)$code]);
            $person = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$person) {
            echo json_encode(['ok' => false, 'code' => $code, 'msg' => 'No resident matches this QR code.']);
            exit;
        }

        $name = trim(preg_replace('/\s+/', ' ',
            ($person['last_name'] ?? '') . ', ' . ($person['first_name'] ?? '') . ' ' .
            ($person['middle_name'] ?? '') . ' ' . ($person['name_ext'] ?? '')), ' ,');

        $age = '';
        if (!empty($person['birthday']) && strpos((string)$person['birthday'], '0000') !== 0) {
            try { $age = (string)(new DateTime($person['birthday']))->diff(new DateTime('today'))->y; } catch (Throwable $e) {}
        }
        if ($age === '' && !empty($person['age'])) $age = (string)(int)$person['age'];

        // Photo: uploaded picture, else the male / female placeholder
        $vp = sc_voter_pics([$person]);
        [$photo, $photoAlt] = sc_photos($person, $vp[(int)$person['id']] ?? null, 240);

        // Household: head + members
        $household = null;
        if (!empty($person['household_id'])) {
            $st = $db->prepare("
                SELECT id, last_name, first_name, middle_name, relationship, sex, birthday, age
                FROM persons WHERE household_id = ?
                ORDER BY (LOWER(relationship) IN ('household head','family head')) DESC, last_name, first_name
            ");
            $st->execute([$person['household_id']]);
            $members = [];
            $headName = '';
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $mn = trim(preg_replace('/\s+/', ' ', ($m['last_name'] ?? '') . ', ' . ($m['first_name'] ?? '') . ' ' . ($m['middle_name'] ?? '')), ' ,');
                $isHead = in_array(strtolower(trim($m['relationship'] ?? '')), ['household head', 'family head'], true);
                if ($isHead && $headName === '') $headName = $mn;
                $mAge = '';
                if (!empty($m['birthday']) && strpos((string)$m['birthday'], '0000') !== 0) {
                    try { $mAge = (string)(new DateTime($m['birthday']))->diff(new DateTime('today'))->y; } catch (Throwable $e) {}
                }
                if ($mAge === '' && !empty($m['age'])) $mAge = (string)(int)$m['age'];
                $members[] = ['id' => (int)$m['id'], 'name' => $mn, 'age' => $mAge, 'rel' => (string)($m['relationship'] ?? ''), 'head' => $isHead, 'me' => (int)$m['id'] === (int)$person['id']];
            }
            $household = ['id' => (int)$person['household_id'], 'head' => $headName, 'members' => $members];
        }

        // Assistance received (column names detected, like the report page)
        $assist = [];
        try {
            $bc = [];
            foreach ($db->query('SHOW COLUMNS FROM received_benefits') as $c) $bc[strtolower($c['Field'])] = $c['Field'];
            $pick = function (array $cands) use ($bc) { foreach ($cands as $c) if (isset($bc[$c])) return $bc[$c]; return null; };
            $bPerson  = $pick(['person_id', 'resident_id', 'persons_id', 'pid']);
            $bProgram = $pick(['program', 'program_name', 'assistance', 'assistance_name', 'assistance_type', 'benefit', 'benefit_name']);
            $bDate    = $pick(['date_received', 'received_date', 'date_given', 'date', 'created_at']);
            $bAmount  = $pick(['amount', 'value', 'cash_amount']);
            if ($bPerson) {
                $sql = 'SELECT ' . ($bProgram ? "`$bProgram`" : "''") . ' AS prog, '
                     . ($bDate ? "`$bDate`" : 'NULL') . ' AS dt, '
                     . ($bAmount ? "`$bAmount`" : 'NULL') . " AS amt
                        FROM received_benefits WHERE `$bPerson` = ?"
                     . ($bDate ? " ORDER BY `$bDate` DESC" : '') . ' LIMIT 50';
                $st = $db->prepare($sql);
                $st->execute([$person['id']]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
                    $d = trim((string)($b['dt'] ?? ''));
                    $assist[] = [
                        'program' => trim((string)$b['prog']) ?: 'Assistance',
                        'date'    => ($d !== '' && strpos($d, '0000') !== 0 && strtotime($d)) ? date('M j, Y', strtotime($d)) : '',
                        'amount'  => $b['amt'] !== null && $b['amt'] !== '' ? (float)$b['amt'] : null,
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('scanner assistance: ' . $e->getMessage());
        }

        echo json_encode(['ok' => true, 'code' => $code, 'person' => [
            'id'        => (int)$person['id'],
            'res'       => trim((string)($person['res_id'] ?? '')),
            'idType'    => trim((string)($person['id_type'] ?? '')),
            'name'      => $name,
            'sex'       => strtoupper(trim((string)($person['sex'] ?? ''))),
            'age'       => $age,
            'birthday'  => !empty($person['birthday']) && strtotime($person['birthday']) ? date('M j, Y', strtotime($person['birthday'])) : '',
            'civil'     => (string)($person['civil_status'] ?? ''),
            'rel'       => (string)($person['relationship'] ?? ''),
            'phone'     => (string)($person['cellphone_no'] ?? ''),
            'status'    => (string)($person['status'] ?? ''),
            'address'   => implode(', ', array_filter([
                                trim((string)($person['purok'] ?? '')),
                                trim((string)($person['barangay'] ?? '')),
                                trim((string)($person['city_municipality'] ?? '')),
                                trim((string)($person['province'] ?? '')),
                           ])),
            'photos'    => $photo,
            'photoAlt'  => $photoAlt,
        ], 'household' => $household, 'assistance' => $assist], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('scanner lookup: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'msg' => 'Could not look up this QR code. Please try again.']);
    }
    exit;
}

$isApp = (($_COOKIE['hh_app'] ?? '') === '1');   // set by /household_apk/
$userName = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: ($_SESSION['username'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f11616">
<meta name="mobile-web-app-capable" content="yes">
<title>QR Scanner — Eastern Samar Household</title>
<link rel="icon" type="image/png" href="/assets/logo/mcl-cares-lg.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<style>
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --panel:#f6f7f7; --dark:#2c3338;
    --font:'Inter',-apple-system,'Segoe UI',Arial,sans-serif;
    --safe-top:env(safe-area-inset-top,0px); --safe-bot:env(safe-area-inset-bottom,0px);
}
* { box-sizing:border-box; -webkit-tap-highlight-color:transparent; }
html, body { margin:0; height:100%; background:#111; color:var(--ink); font-family:var(--font); font-size:15px; -webkit-font-smoothing:antialiased; overscroll-behavior:none; }
button { font-family:inherit; }

/* Top bar (same red bar as the site) */
.sc-top { position:fixed; top:0; left:0; right:0; z-index:30; padding:var(--safe-top) 12px 0; height:calc(56px + var(--safe-top)); background:var(--red); color:#fff; display:flex; align-items:center; gap:10px; }
.sc-top img { height:30px; filter:drop-shadow(1px 0 0 #fff) drop-shadow(-1px 0 0 #fff) drop-shadow(0 1px 0 #fff) drop-shadow(0 -1px 0 #fff); }
.sc-top .t { font-weight:700; font-size:1rem; letter-spacing:.03em; text-transform:uppercase; line-height:1.1; }
.sc-top .u { font-size:.72rem; opacity:.85; }
.sc-top .sp { flex:1; }
.sc-ic { width:40px; height:40px; border:0; border-radius:50%; background:transparent; color:#fff; font-size:1.2rem; display:flex; align-items:center; justify-content:center; cursor:pointer; }
.sc-ic:active { background:rgba(255,255,255,.2); }
.sc-ic.on { background:#fff; color:var(--red); }
.sc-ic[hidden] { display:none; }

/* Camera */
.sc-cam { position:fixed; inset:calc(56px + var(--safe-top)) 0 0 0; background:#000; overflow:hidden; }
#reader { position:absolute !important; inset:0; width:100% !important; height:100% !important; }
#reader video { position:absolute; inset:0; width:100% !important; height:100% !important; object-fit:cover; }
#reader > div:not(#qr-shaded-region) { display:none !important; }   /* the library's "Scanner paused" text */
#reader__dashboard, #reader__header_message, #reader img[alt="Info icon"], #qr-shaded-region { display:none !important; }

/* Aim box with corner brackets + moving line */
.sc-aim { position:absolute; left:50%; top:42%; width:min(68vw, 300px); aspect-ratio:1; transform:translate(-50%,-50%); box-shadow:0 0 0 9999px rgba(0,0,0,.45); pointer-events:none; z-index:5; }
.sc-aim i { position:absolute; width:34px; height:34px; border:4px solid #fff; }
.sc-aim i:nth-child(1) { left:-2px; top:-2px; border-right:0; border-bottom:0; }
.sc-aim i:nth-child(2) { right:-2px; top:-2px; border-left:0; border-bottom:0; }
.sc-aim i:nth-child(3) { left:-2px; bottom:-2px; border-right:0; border-top:0; }
.sc-aim i:nth-child(4) { right:-2px; bottom:-2px; border-left:0; border-top:0; }
.sc-aim b { position:absolute; left:6%; right:6%; height:2px; background:var(--red); box-shadow:0 0 12px 2px rgba(241,22,22,.8); animation:scLine 2.2s ease-in-out infinite; }
@keyframes scLine { 0%,100% { top:6%; } 50% { top:94%; } }
.sc-cam.paused .sc-aim b { animation-play-state:paused; opacity:0; }
.sc-hint { position:absolute; left:0; right:0; top:calc(42% + min(34vw, 150px) + 18px); text-align:center; color:#fff; font-size:.88rem; font-weight:500; z-index:6; text-shadow:0 1px 3px rgba(0,0,0,.6); padding:0 24px; }

/* Bottom tools */
.sc-tools { position:absolute; left:0; right:0; bottom:0; z-index:6; padding:14px 16px calc(16px + var(--safe-bot)); display:flex; gap:10px; justify-content:center; background:linear-gradient(to top, rgba(0,0,0,.65), transparent); }
.sc-tool { flex:1; max-width:140px; height:52px; border:1px solid rgba(255,255,255,.35); border-radius:2px; background:rgba(0,0,0,.35); color:#fff; font-size:.75rem; font-weight:600; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:2px; cursor:pointer; }
.sc-tool i { font-size:1.15rem; }
.sc-tool:active { background:rgba(255,255,255,.18); }

/* Camera messages (permission, errors) */
.sc-msg { position:absolute; inset:0; z-index:8; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:12px; padding:32px; text-align:center; color:#fff; background:#111; }
.sc-msg[hidden] { display:none; }
.sc-msg > i { font-size:2.4rem; opacity:.85; }
.sc-msg .sc-btn { min-width:180px; justify-content:center; text-decoration:none; }
.sc-msg p { margin:0; font-size:.9rem; line-height:1.5; opacity:.9; max-width:340px; }
.sc-btn { height:44px; padding:0 22px; border-radius:2px; border:1px solid var(--blue); background:var(--blue); color:#fff; font-weight:600; font-size:.88rem; display:inline-flex; align-items:center; justify-content:center; gap:6px; cursor:pointer; }
.sc-btn.ghost { background:#fff; color:var(--ink); border-color:var(--line); }
.sc-btn.dark  { background:transparent; color:#fff; border-color:rgba(255,255,255,.5); }

/* Result sheet (slides up, same flat look as the site) */
.sc-sheet { position:fixed; left:0; right:0; bottom:0; z-index:40; max-height:88vh; background:#fff; border-top:1px solid var(--line); transform:translateY(100%); transition:transform .28s ease; display:flex; flex-direction:column; padding-bottom:var(--safe-bot); }
.sc-sheet.open { transform:translateY(0); }
.sc-dim { position:fixed; inset:0; z-index:35; background:#00000066; opacity:0; pointer-events:none; transition:opacity .25s; }
.sc-dim.open { opacity:1; pointer-events:auto; }
.sc-sheet-h { height:52px; flex:none; padding:0 8px 0 16px; display:flex; align-items:center; justify-content:space-between; border-bottom:1px solid var(--line); }
.sc-sheet-h .t { font-weight:700; font-size:.95rem; letter-spacing:.03em; text-transform:uppercase; display:flex; align-items:center; gap:8px; }
.sc-sheet-h .t i.ok { color:#198754; }
.sc-sheet-h .t i.bad { color:var(--red); }
.sc-x { width:40px; height:40px; border:0; background:transparent; color:var(--muted); font-size:1.5rem; line-height:1; cursor:pointer; }
.sc-sheet-b { flex:1; overflow-y:auto; -webkit-overflow-scrolling:touch; }
.sc-sheet-f { flex:none; display:flex; gap:8px; padding:12px 16px; border-top:1px solid var(--line); }
.sc-sheet-f .sc-btn { flex:1; }

.sc-who { display:flex; gap:14px; padding:16px; border-bottom:1px solid var(--line); }
.sc-photo { width:84px; height:84px; flex:none; border:1px solid var(--line); background:#fff; overflow:hidden; }
.sc-photo img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }
.sc-who h2 { font-size:1.05rem; font-weight:700; margin:0 0 4px; line-height:1.25; text-transform:uppercase; }
.sc-tags { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
.sc-tag { font-size:.7rem; font-weight:700; letter-spacing:.03em; text-transform:uppercase; padding:2px 8px; border:1px solid var(--line); color:var(--muted); border-radius:2px; }
.sc-tag.blue { border-color:#c9ccff; background:#eef0ff; color:var(--blue); }
.sc-tag.yel  { border-color:#ffe08a; background:#fff3cd; color:#7a5b00; }
.sc-id { font-size:.78rem; color:var(--muted); }

.sc-sec { padding:12px 16px 4px; font-size:.68rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--muted); background:var(--panel); border-bottom:1px solid var(--line); }
.sc-rows { margin:0; }
.sc-row { display:grid; grid-template-columns:120px 1fr; border-bottom:1px solid var(--line); font-size:.86rem; }
.sc-row dt { padding:9px 12px 9px 16px; color:var(--muted); font-size:.72rem; font-weight:600; letter-spacing:.04em; text-transform:uppercase; background:#fafafa; border-right:1px solid var(--line); display:flex; align-items:center; }
.sc-row dd { margin:0; padding:9px 16px 9px 12px; font-weight:500; word-break:break-word; }

.sc-aid { display:grid; grid-template-columns:1fr auto; gap:2px 10px; padding:10px 16px; border-bottom:1px solid var(--line); background:#fff8e1; }
.sc-aid b { font-size:.86rem; }
.sc-aid span { font-size:.82rem; font-weight:700; color:#7a5b00; text-align:right; }
.sc-aid small { grid-column:1 / -1; font-size:.74rem; color:var(--muted); }
.sc-none { padding:14px 16px; font-size:.84rem; color:var(--muted); border-bottom:1px solid var(--line); }

/* Member switcher: one chip per household member, scrolls sideways */
.sc-switch { flex:none; display:flex; gap:6px; overflow-x:auto; padding:8px 12px; border-bottom:1px solid var(--line); background:var(--panel); scrollbar-width:none; }
.sc-switch::-webkit-scrollbar { display:none; }
.sc-switch[hidden] { display:none; }
.sc-chip { flex:none; max-width:170px; height:34px; padding:0 12px; border:1px solid var(--line); border-radius:999px; background:#fff; color:var(--ink); font:600 .76rem var(--font); display:inline-flex; align-items:center; gap:6px; cursor:pointer; white-space:nowrap; }
.sc-chip span { overflow:hidden; text-overflow:ellipsis; }
.sc-chip.head { border-color:#ffe08a; background:#fff8e1; }
.sc-chip.on { background:var(--blue); border-color:var(--blue); color:#fff; }
.sc-chip .dot { width:6px; height:6px; border-radius:50%; background:var(--red); flex:none; }
.sc-chip.on .dot { background:#fff; }
.sc-nav { display:flex; align-items:center; gap:2px; }
.sc-nav button { width:36px; height:36px; border:1px solid var(--line); border-radius:2px; background:#fff; color:var(--ink); font-size:1rem; display:flex; align-items:center; justify-content:center; cursor:pointer; }
.sc-nav button:disabled { opacity:.35; cursor:default; }
.sc-nav[hidden] { display:none; }
/* Household members table */
.sc-mtbl { width:100%; border-collapse:collapse; font-size:.82rem; }
.sc-mtbl th { text-align:left; font-size:.66rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#0c1a55; background:#cfe2ff; border:1px solid #b6d4fe; padding:7px 10px; }
.sc-mtbl td { border:1px solid var(--line); padding:9px 10px; vertical-align:middle; }
.sc-mtbl th.c, .sc-mtbl td.c { text-align:center; width:52px; }
.sc-mtbl td.r { color:var(--muted); font-size:.7rem; text-transform:uppercase; letter-spacing:.03em; }
.sc-mtbl tr.head td { background:#fff3cd; font-weight:700; }
.sc-mtbl tr.view td { background:#e4e7ff; }
.sc-mtbl .tag { display:inline-block; margin-left:4px; font-size:.62rem; font-weight:700; color:var(--blue); text-transform:uppercase; }
/* Name search results (Type code box) */
.sc-found { max-height:46vh; overflow-y:auto; border-top:1px solid var(--line); }
.sc-found:empty { display:none; }
.sc-found button { width:100%; border:0; border-bottom:1px solid var(--line); background:#fff; text-align:left; font:inherit; color:var(--ink); padding:8px 16px 8px 12px; cursor:pointer; display:flex; align-items:center; gap:12px; }
.sc-found .ph { flex:none; width:44px; height:44px; border:1px solid var(--line); background:var(--panel); overflow:hidden; }
.sc-found .ph img { width:100%; height:100%; object-fit:cover; display:block; }
.sc-found .tx { min-width:0; flex:1; }
.sc-found button:active { background:#f6f7ff; }
.sc-found b { display:block; font-size:.86rem; }
.sc-found small { color:var(--muted); font-size:.72rem; }
.sc-found .msg { padding:12px 16px; font-size:.8rem; color:var(--muted); }
.sc-mem { width:100%; border:0; border-bottom:1px solid var(--line); background:#fff; text-align:left; font:inherit; color:var(--ink); cursor:pointer; display:flex; align-items:center; justify-content:space-between; gap:10px; padding:11px 16px; font-size:.84rem; }
.sc-mem:active { background:#f6f7ff; }
.sc-mem .go { color:var(--muted); font-size:.8rem; margin-left:6px; }
.sc-mem.view { background:#e4e7ff !important; font-weight:700; }
.sc-mem.view .go { display:none; }

.sc-back { display:inline-flex; align-items:center; gap:6px; margin:10px 16px 0; padding:0 10px; height:30px; border:1px solid var(--line); border-radius:2px; background:#fff; font:600 .76rem var(--font); color:var(--blue); cursor:pointer; }
.sc-mem.head { background:#fff3cd; font-weight:700; }
.sc-mem.me { box-shadow:none; background:#eef0ff; }
.sc-mem small { color:var(--muted); font-size:.72rem; text-transform:uppercase; letter-spacing:.03em; text-align:right; }

.sc-bad { padding:28px 20px; text-align:center; }
.sc-bad i { font-size:2.4rem; color:var(--red); }
.sc-bad p { margin:8px 0 0; color:var(--muted); font-size:.88rem; }
.sc-bad code { display:inline-block; margin-top:10px; padding:4px 10px; background:var(--panel); border:1px solid var(--line); font-size:.82rem; word-break:break-all; color:var(--ink); }

/* Manual entry dialog */
.sc-manual { position:fixed; left:16px; right:16px; top:50%; transform:translateY(-50%); z-index:45; background:#fff; border:1px solid var(--line); max-width:420px; margin:0 auto; display:none; }
.sc-manual.open { display:block; }
.sc-manual .sc-sheet-h { height:48px; }
.sc-manual .b { padding:16px; }
.sc-manual label { display:block; font-size:.72rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:var(--muted); margin-bottom:6px; }
.sc-manual input { width:100%; height:44px; padding:0 12px; border:1px solid var(--line); border-radius:0; font:1rem var(--font); outline:none; }
.sc-manual input:focus { border-color:var(--blue); }

/* Busy */
.sc-busy { position:fixed; inset:0; z-index:50; display:none; align-items:center; justify-content:center; background:#00000066; }
.sc-busy.on { display:flex; }
.sc-spin { width:42px; height:42px; border:4px solid rgba(255,255,255,.35); border-top-color:#fff; border-radius:50%; animation:scSpin .7s linear infinite; }
@keyframes scSpin { to { transform:rotate(360deg); } }

/* Recent scans (small list in the menu) */
.sc-recent { position:fixed; top:calc(56px + var(--safe-top)); right:8px; z-index:32; width:280px; max-width:calc(100vw - 16px); background:#fff; border:1px solid var(--line); box-shadow:0 8px 24px rgba(30,30,30,.2); display:none; }
.sc-recent.open { display:block; }
.sc-recent .h { padding:10px 14px; font-size:.68rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--muted); border-bottom:1px solid var(--line); display:flex; justify-content:space-between; align-items:center; }
.sc-recent .h button { border:0; background:none; color:var(--red); font-size:.72rem; font-weight:700; cursor:pointer; }
.sc-recent .it { width:100%; text-align:left; border:0; border-bottom:1px solid var(--line); background:#fff; padding:9px 14px; cursor:pointer; display:block; }
.sc-recent .it:last-child { border-bottom:0; }
.sc-recent .it b { display:block; font-size:.84rem; }
.sc-recent .it small { font-size:.72rem; color:var(--muted); }
.sc-recent .empty { padding:14px; font-size:.82rem; color:var(--muted); }
</style>
</head>
<body>

<header class="sc-top">
    <img src="/assets/logo/mcl-cares-lg.png" alt="MCL Cares">
    <div>
        <div class="t">QR Scanner</div>
        <div class="u"><?= htmlspecialchars($userName) ?></div>
    </div>
    <span class="sp"></span>
    <button type="button" class="sc-ic" id="scTorch" title="Flashlight" hidden><i class="bi bi-lightning-charge"></i></button>
    <button type="button" class="sc-ic" id="scHistoryBtn" title="Recent scans"><i class="bi bi-clock-history"></i></button>
    <?php if ($isApp): ?>
    <a class="sc-ic" href="/household_apk/" title="Back to the app"><i class="bi bi-grid"></i></a>
    <?php else: ?>
    <a class="sc-ic" href="../backend/pages/index.php" title="Back to dashboard"><i class="bi bi-house-door"></i></a>
    <?php endif; ?>
</header>

<div class="sc-recent" id="scRecent"></div>

<main class="sc-cam" id="scCam">
    <div id="reader"></div>
    <div class="sc-aim"><i></i><i></i><i></i><i></i><b></b></div>
    <div class="sc-hint" id="scHint">Point the camera at a resident's QR code</div>

    <div class="sc-tools">
        <button type="button" class="sc-tool" id="scSwitch"><i class="bi bi-arrow-repeat"></i>Switch camera</button>
        <label class="sc-tool" for="scFile"><i class="bi bi-image"></i>From photo</label>
        <button type="button" class="sc-tool" id="scManualBtn"><i class="bi bi-keyboard"></i>Type code</button>
    </div>
    <input type="file" id="scFile" accept="image/*" hidden>

    <div class="sc-msg" id="scMsg" hidden></div>
</main>

<div class="sc-dim" id="scDim"></div>

<!-- Result -->
<section class="sc-sheet" id="scSheet" aria-live="polite">
    <div class="sc-sheet-h">
        <div class="t" id="scSheetTitle"><i class="bi bi-check-circle-fill ok"></i> Resident found</div>
        <div class="sc-nav" id="scNav" hidden>
            <button type="button" id="scPrev" aria-label="Previous member"><i class="bi bi-chevron-left"></i></button>
            <button type="button" id="scNextMem" aria-label="Next member"><i class="bi bi-chevron-right"></i></button>
        </div>
        <button type="button" class="sc-x" id="scSheetX" aria-label="Close">&times;</button>
    </div>
    <div class="sc-switch" id="scSwitchBar" hidden></div>
    <div class="sc-sheet-b" id="scSheetBody"></div>
    <div class="sc-sheet-f">
        <button type="button" class="sc-btn" id="scNext"><i class="bi bi-qr-code-scan"></i> Scan next</button>
    </div>
</section>

<!-- Type the code -->
<div class="sc-manual" id="scManual">
    <div class="sc-sheet-h">
        <div class="t"><i class="bi bi-keyboard"></i> Type code</div>
        <button type="button" class="sc-x" data-close-manual aria-label="Close">&times;</button>
    </div>
    <form class="b" id="scManualForm" autocomplete="off">
        <label for="scManualInput">ID number, resident no. or name</label>
        <input type="text" id="scManualInput" inputmode="text" placeholder="e.g. 0123-4567-8901 or Dela Cruz Juan">
    </form>
    <div class="sc-found" id="scFound"></div>
    <div class="sc-sheet-f">
        <button type="button" class="sc-btn ghost" data-close-manual>Cancel</button>
        <button type="submit" class="sc-btn" form="scManualForm"><i class="bi bi-search"></i> Find</button>
    </div>
</div>

<div class="sc-busy" id="scBusy"><div class="sc-spin"></div></div>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    'use strict';

    var $ = function (id) { return document.getElementById(id); };
    var cam = $('scCam'), msg = $('scMsg'), sheet = $('scSheet'), dim = $('scDim'), busy = $('scBusy');
    var scanner = null, cameras = [], camIndex = 0, running = false, paused = false, torchOn = false, lastCode = '', lastAt = 0;

    // <img> that tries each photo in turn, then the placeholder
    function photoImg(list, alt, lazy) {
        list = (list || []).slice();
        if (!list.length) list.push(alt);
        return '<img src="' + esc(list[0]) + '" alt=""' + (lazy ? ' loading="lazy"' : '') +
            ' data-next="' + esc(JSON.stringify(list.slice(1).concat([alt]))) + '" onerror="scImgNext(this)">';
    }
    window.scImgNext = function (img) {
        var next = [];
        try { next = JSON.parse(img.getAttribute('data-next') || '[]'); } catch (e) {}
        if (!next.length) { img.onerror = null; return; }
        img.setAttribute('data-next', JSON.stringify(next.slice(1)));
        img.src = next[0];
    };
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]; }); }
    function peso(n) { return '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }

    function showMsg(icon, text, buttons) {
        msg.innerHTML = '<i class="bi bi-' + icon + '"></i><p>' + text + '</p>' + (buttons || '');
        msg.hidden = false;
    }
    msg.addEventListener('click', function (e) {
        if (e.target.closest('[data-msg-close]')) { msg.hidden = true; resume(); }
    });

    /* ── Inside the Android app ─────────────────────────────────────────── */
    var IS_APP = <?= $isApp ? 'true' : 'false' ?>;
    // Session ended while scanning → back to the sign-in page
    function authed(r) {
        if (r.status === 401) {
            location.replace(IS_APP ? '/household_apk/?expired=1' : '../?login=1');
            throw new Error('signed out');
        }
        return r;
    }

    if (typeof Html5Qrcode === 'undefined') {
        showMsg('wifi-off', 'The scanner could not load. Check your internet connection, then try again.',
            '<button class="sc-btn" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> Reload</button>');
        return;
    }

    /* ── Camera ─────────────────────────────────────────────────────────── */
    var CONFIG = {
        fps: 12,
        // No scan box: the whole camera picture is read, so the code doesn't have to sit exactly in the frame
        disableFlip: false
    };

    function pickBackCamera() {
        var i = cameras.findIndex(function (c) { return /back|rear|environment/i.test(c.label); });
        return i >= 0 ? i : cameras.length - 1;   // last one is usually the back camera on phones
    }

    function start() {
        msg.hidden = true;
        if (!scanner) scanner = new Html5Qrcode('reader', { verbose: false });
        var source = cameras.length ? { deviceId: { exact: cameras[camIndex].id } } : { facingMode: 'environment' };
        return scanner.start(source, CONFIG, onScan, function () {})
            .then(function () { running = true; paused = false; cam.classList.remove('paused'); setupTorch(); })
            .catch(function (err) {
                running = false;
                var text = String(err || '');
                if (/NotAllowed|Permission/i.test(text)) {
                    showMsg('camera-video-off', 'Camera access is blocked. Allow the camera for this app in your phone settings, then tap <b>Try again</b>. You can still scan from a photo or type the code.',
                        '<button class="sc-btn" id="scRetry"><i class="bi bi-arrow-clockwise"></i> Try again</button>');
                } else if (/NotFound|no camera|Requested device not found/i.test(text)) {
                    showMsg('camera', 'No camera was found on this device. Scan from a photo or type the code instead.', '');
                } else if (location.protocol !== 'https:' && location.hostname !== 'localhost') {
                    showMsg('shield-lock', 'The camera only works over a secure (https) connection.', '');
                } else {
                    showMsg('exclamation-circle', 'The camera could not start. Close other apps using the camera, then tap <b>Try again</b>.',
                        '<button class="sc-btn" id="scRetry"><i class="bi bi-arrow-clockwise"></i> Try again</button>');
                }
                var r = $('scRetry'); if (r) r.onclick = init;
            });
    }

    function stop() {
        if (scanner && running) return scanner.stop().then(function () { running = false; }).catch(function () { running = false; });
        return Promise.resolve();
    }

    function pause() {
        paused = true;
        cam.classList.add('paused');
        if (scanner && running) { try { scanner.pause(true); } catch (e) {} }
    }
    function resume() {
        paused = false;
        cam.classList.remove('paused');
        if (scanner && running) { try { scanner.resume(); } catch (e) { start(); } }
        else start();
    }

    function init() {
        showMsg('camera', 'Starting the camera…', '');
        Html5Qrcode.getCameras().then(function (list) {
            cameras = list || [];
            camIndex = pickBackCamera();
            $('scSwitch').style.display = cameras.length > 1 ? '' : 'none';
            start();
        }).catch(function () { cameras = []; start(); });
    }

    $('scSwitch').addEventListener('click', function () {
        if (cameras.length < 2) return;
        camIndex = (camIndex + 1) % cameras.length;
        stop().then(start);
    });

    // Flashlight (only on phones whose camera supports it)
    function setupTorch() {
        var btn = $('scTorch');
        btn.hidden = true; torchOn = false; btn.classList.remove('on');
        try {
            var caps = scanner.getRunningTrackCameraCapabilities();
            if (caps && caps.torchFeature && caps.torchFeature().isSupported()) btn.hidden = false;
        } catch (e) {}
    }
    $('scTorch').addEventListener('click', function () {
        try {
            var t = scanner.getRunningTrackCameraCapabilities().torchFeature();
            torchOn = !torchOn;
            t.apply(torchOn).then(function () { $('scTorch').classList.toggle('on', torchOn); });
        } catch (e) {}
    });

    /* ── Scan → look up ─────────────────────────────────────────────────── */
    function onScan(text) {
        if (paused) return;
        var now = Date.now();
        if (text === lastCode && now - lastAt < 2500) return;   // same code held in front of the camera
        lastCode = text; lastAt = now;
        if (navigator.vibrate) navigator.vibrate(60);
        pause();
        lookup(text);
    }

    /* ── Switching between household members ─────────────────────────────
       The scanned person stays marked; use the chips or arrows at the top of the sheet (or swipe) to switch. */
    var scannedId = null, viewId = null, members = [];

    function loadMember(id, asScanned) {
        if (!id || (!asScanned && String(id) === String(viewId))) return;
        busy.classList.add('on');
        fetch('?lookup=&pid=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(authed).then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; }); })
            .then(function (res) {
                busy.classList.remove('on');
                if (res.ok) { showPerson(res, !asScanned); if (asScanned) remember(res); }
                else showNotFound(res.msg || 'This member could not be loaded.', '');
            })
            .catch(function () { busy.classList.remove('on'); showNotFound('Could not reach the server. Check your connection and try again.', ''); });
    }
    function stepMember(d) {
        if (members.length < 2) return;
        var i = members.findIndex(function (m) { return String(m.id) === String(viewId); });
        var j = i + d;
        if (j < 0 || j >= members.length) return;
        loadMember(members[j].id);
    }
    $('scPrev').addEventListener('click', function () { stepMember(-1); });
    $('scNextMem').addEventListener('click', function () { stepMember(1); });
    $('scSwitchBar').addEventListener('click', function (e) { var c = e.target.closest('.sc-chip'); if (c) loadMember(c.getAttribute('data-id')); });
    $('scSheetBody').addEventListener('click', function (e) {
        if (e.target.closest('.sc-back')) loadMember(scannedId);
    });
    // Swipe left / right on the details to go to the next / previous member
    (function () {
        var x0 = null, y0 = null, body = $('scSheetBody');
        body.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
        body.addEventListener('touchend', function (e) {
            if (x0 === null) return;
            var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
            x0 = null;
            if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.5) stepMember(dx < 0 ? 1 : -1);
        }, { passive: true });
    })();

    function renderSwitcher() {
        var bar = $('scSwitchBar'), nav = $('scNav');
        if (members.length < 2) { bar.hidden = true; nav.hidden = true; return; }
        bar.innerHTML = members.map(function (m) {
            var first = (m.name.split(',')[1] || m.name).trim().split(' ')[0] || m.name;
            return '<button type="button" class="sc-chip' + (m.head ? ' head' : '') + (String(m.id) === String(viewId) ? ' on' : '') + '" data-id="' + m.id + '" title="' + esc(m.name) + '">' +
                (String(m.id) === String(scannedId) ? '<i class="dot" title="Scanned"></i>' : '') +
                '<span>' + esc(first) + '</span></button>';
        }).join('');
        bar.hidden = false;
        var on = bar.querySelector('.sc-chip.on');
        if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest', inline: 'center' });
        var i = members.findIndex(function (m) { return String(m.id) === String(viewId); });
        $('scPrev').disabled = i <= 0;
        $('scNextMem').disabled = i < 0 || i >= members.length - 1;
        nav.hidden = false;
    }


    function lookup(code) {
        busy.classList.add('on');
        fetch('?lookup=' + encodeURIComponent(code), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(authed).then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; }); })
            .then(function (res) {
                busy.classList.remove('on');
                if (res.ok) { showPerson(res); remember(res); }
                else showNotFound(res.msg || 'No resident matches this QR code.', res.code || code);
            })
            .catch(function () {
                busy.classList.remove('on');
                showNotFound('Could not reach the server. Check your connection and try again.', code);
            });
    }

    /* ── Result sheet ───────────────────────────────────────────────────── */
    function openSheet() { sheet.classList.add('open'); dim.classList.add('open'); }
    function closeSheet() { sheet.classList.remove('open'); dim.classList.remove('open'); resume(); }

    function row(label, value) {
        return value ? '<div class="sc-row"><dt>' + label + '</dt><dd>' + esc(value) + '</dd></div>' : '';
    }

    function showPerson(res, switched) {
        var p = res.person, hh = res.household, aid = res.assistance || [];
        if (!switched) scannedId = p.id;
        viewId = p.id;
        members = (hh && hh.members) ? hh.members : [];
        var isScanned = String(p.id) === String(scannedId);
        $('scSheetTitle').innerHTML = isScanned
            ? '<i class="bi bi-check-circle-fill ok"></i> Resident found'
            : '<i class="bi bi-people-fill" style="color:var(--blue);"></i> Household member';

        var tags = '';
        if (p.rel)  tags += '<span class="sc-tag' + (/household head|family head/i.test(p.rel) ? ' yel' : ' blue') + '">' + esc(p.rel) + '</span>';
        if (p.status) tags += '<span class="sc-tag">' + esc(p.status) + '</span>';
        if (aid.length) tags += '<span class="sc-tag yel"><i class="bi bi-gift-fill"></i> ' + aid.length + ' assistance</span>';

        var html = (!isScanned ? '<button type="button" class="sc-back"><i class="bi bi-arrow-left"></i> Back to scanned resident</button>' : '') +
            '<div class="sc-who">' +
            '<div class="sc-photo">' + photoImg(p.photos, p.photoAlt) + '</div>' +
            '<div style="min-width:0;"><h2>' + esc(p.name) + '</h2>' +
            '<div class="sc-id">' + (p.res ? esc(p.idType || 'ID') + ': ' + esc(p.res) : 'Resident no. ' + p.id) + '</div>' +
            '<div class="sc-tags">' + tags + '</div></div></div>';

        html += '<div class="sc-sec">Details</div><dl class="sc-rows">' +
            row('Sex', p.sex) + row('Age', p.age ? p.age + ' years old' : '') + row('Birthday', p.birthday) +
            row('Civil status', p.civil) + row('Cellphone', p.phone) + row('Address', p.address) + '</dl>';

        html += '<div class="sc-sec">Assistance received</div>';
        if (aid.length) {
            html += aid.map(function (a) {
                return '<div class="sc-aid"><b>' + esc(a.program) + '</b><span>' + (a.amount != null ? peso(a.amount) : '') + '</span>' +
                       '<small>' + (a.date ? 'Received ' + esc(a.date) : 'Date not recorded') + '</small></div>';
            }).join('');
        } else {
            html += '<div class="sc-none">No assistance recorded yet.</div>';
        }

        if (hh && hh.members && hh.members.length) {
            html += '<div class="sc-sec">Household · ' + hh.members.length + ' member' + (hh.members.length === 1 ? '' : 's') + '</div>';
            html += '<table class="sc-mtbl"><thead><tr><th>Name</th><th class="c">Age</th><th>Relationship</th></tr></thead><tbody>' +
                hh.members.map(function (m) {
                    var scanned = String(m.id) === String(scannedId), viewing = String(m.id) === String(viewId);
                    return '<tr class="' + (m.head ? 'head' : '') + (viewing ? ' view' : '') + '">' +
                        '<td>' + esc(m.name) + (scanned ? '<span class="tag">scanned</span>' : '') + (viewing && !scanned ? '<span class="tag">viewing</span>' : '') + '</td>' +
                        '<td class="c">' + (m.age !== '' && m.age != null ? esc(m.age) : '—') + '</td>' +
                        '<td class="r">' + esc(m.rel) + '</td></tr>';
                }).join('') + '</tbody></table>';
        }

        $('scSheetBody').innerHTML = html;
        $('scSheetBody').scrollTop = 0;
        renderSwitcher();
        openSheet();
    }

    function showNotFound(text, code) {
        $('scSwitchBar').hidden = true; $('scNav').hidden = true;
        $('scSheetTitle').innerHTML = '<i class="bi bi-x-circle-fill bad"></i> Not found';
        $('scSheetBody').innerHTML = '<div class="sc-bad"><i class="bi bi-qr-code"></i><p>' + esc(text) + '</p>' +
            (code ? '<code>' + esc(code) + '</code>' : '') + '</div>';
        if (navigator.vibrate) navigator.vibrate([80, 60, 80]);
        openSheet();
    }

    $('scNext').addEventListener('click', closeSheet);
    $('scSheetX').addEventListener('click', closeSheet);
    dim.addEventListener('click', function () { if (sheet.classList.contains('open')) closeSheet(); });

    /* ── Scan from a photo ──────────────────────────────────────────────── */
    $('scFile').addEventListener('change', function () {
        var f = this.files && this.files[0];
        this.value = '';
        if (!f) return;
        pause();
        // A hidden holder is required by the library for file scans
        var holder = document.getElementById('scFileHolder');
        if (!holder) { holder = document.createElement('div'); holder.id = 'scFileHolder'; holder.style.display = 'none'; document.body.appendChild(holder); }
        var fileScanner = new Html5Qrcode('scFileHolder', { verbose: false });
        busy.classList.add('on');
        fileScanner.scanFile(f, false)
            .then(function (text) { busy.classList.remove('on'); lookup(text); })
            .catch(function () { busy.classList.remove('on'); showNotFound('No QR code was found in that photo. Try a clearer, closer picture.', ''); });
    });

    /* ── Type the code ──────────────────────────────────────────────────── */
    var manual = $('scManual');
    function openManual() { pause(); $('scFound').innerHTML = ''; manual.classList.add('open'); dim.classList.add('open'); setTimeout(function () { $('scManualInput').focus(); }, 50); }
    function closeManual(resumeCam) { manual.classList.remove('open'); if (!sheet.classList.contains('open')) dim.classList.remove('open'); if (resumeCam) resume(); }
    $('scManualBtn').addEventListener('click', openManual);
    document.querySelectorAll('[data-close-manual]').forEach(function (b) { b.addEventListener('click', function () { closeManual(true); }); });
    // Letters only → name search; anything with digits → ID / resident no.
    function isName(v) { return /[a-zñ]/i.test(v) && !/\d/.test(v); }
    var findTimer = null, findCtl = null;
    function findName(v) {
        var box = $('scFound');
        if (findCtl) findCtl.abort();
        if (v.length < 2) { box.innerHTML = ''; return; }
        findCtl = window.AbortController ? new AbortController() : null;
        box.innerHTML = '<div class="msg">Searching…</div>';
        fetch('?find=' + encodeURIComponent(v), { credentials: 'same-origin', signal: findCtl ? findCtl.signal : undefined, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(authed).then(function (r) { return r.json(); })
            .then(function (res) {
                var rows = res.rows || [];
                if (!rows.length) { box.innerHTML = '<div class="msg">' + (res.ok === false ? esc(res.msg) : 'No resident with that name.') + '</div>'; return; }
                box.innerHTML = rows.map(function (r) {
                    return '<button type="button" data-id="' + r.id + '">' +
                        '<span class="ph">' + photoImg(r.photos, r.photoAlt, true) + '</span>' +
                        '<span class="tx"><b>' + esc(r.name) + '</b><small>' +
                        [r.age !== '' ? r.age + ' yrs' : '', r.rel, r.addr].filter(Boolean).map(esc).join(' · ') + '</small></span></button>';
                }).join('') + (rows.length >= 30 ? '<div class="msg">Showing first 30 — type more of the name.</div>' : '');
            })
            .catch(function (err) { if (err && err.name === 'AbortError') return; box.innerHTML = '<div class="msg">Could not reach the server.</div>'; });
    }
    $('scManualInput').addEventListener('input', function () {
        var v = this.value.trim();
        clearTimeout(findTimer);
        if (!isName(v)) { $('scFound').innerHTML = ''; if (findCtl) findCtl.abort(); return; }
        findTimer = setTimeout(function () { findName(v); }, 250);
    });
    $('scFound').addEventListener('click', function (e) {
        var b = e.target.closest('button[data-id]');
        if (!b) return;
        closeManual(false);
        $('scManualInput').value = ''; $('scFound').innerHTML = '';
        loadMember(b.getAttribute('data-id'), true);
    });
    $('scManualForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var v = $('scManualInput').value.trim();
        if (!v) { $('scManualInput').focus(); return; }
        if (isName(v)) {
            var hits = $('scFound').querySelectorAll('button[data-id]');
            if (hits.length === 1) { hits[0].click(); return; }
            clearTimeout(findTimer); findName(v);   // show the list to pick from
            return;
        }
        closeManual(false);
        $('scManualInput').value = '';
        lookup(v);
    });

    /* ── Recent scans (kept on this phone only) ─────────────────────────── */
    var KEY = 'scRecent';
    function getRecent() { try { return JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) { return []; } }
    function remember(res) {
        var list = getRecent().filter(function (x) { return x.code !== res.code; });
        list.unshift({ code: res.code, name: res.person.name, at: Date.now() });
        try { localStorage.setItem(KEY, JSON.stringify(list.slice(0, 15))); } catch (e) {}
    }
    var recent = $('scRecent');
    function renderRecent() {
        var list = getRecent();
        recent.innerHTML = '<div class="h">Recent scans' + (list.length ? '<button type="button" id="scClear">Clear</button>' : '') + '</div>' +
            (list.length ? list.map(function (x) {
                return '<button type="button" class="it" data-code="' + esc(x.code) + '"><b>' + esc(x.name) + '</b><small>' +
                    new Date(x.at).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) + '</small></button>';
            }).join('') : '<div class="empty">No scans yet on this phone.</div>');
        var c = $('scClear');
        if (c) c.onclick = function () { try { localStorage.removeItem(KEY); } catch (e) {} renderRecent(); };
    }
    $('scHistoryBtn').addEventListener('click', function (e) {
        e.stopPropagation();
        if (recent.classList.toggle('open')) renderRecent();
    });
    recent.addEventListener('click', function (e) {
        var it = e.target.closest('.it');
        if (!it) return;
        recent.classList.remove('open');
        pause();
        lookup(it.getAttribute('data-code'));
    });
    document.addEventListener('click', function (e) { if (!e.target.closest('.sc-recent')) recent.classList.remove('open'); });

    /* ── App lifecycle: free the camera when the app goes to the background ── */
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) stop();
        else if (!sheet.classList.contains('open') && !manual.classList.contains('open')) start();
    });
    // Android back button inside the app: close the open panel first
    history.pushState({ sc: 1 }, '');
    window.addEventListener('popstate', function () {
        if (sheet.classList.contains('open')) { closeSheet(); history.pushState({ sc: 1 }, ''); }
        else if (manual.classList.contains('open')) { closeManual(true); history.pushState({ sc: 1 }, ''); }
    });

    init();
})();
</script>
</body>
</html>