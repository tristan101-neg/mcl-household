<?php
// backend/pages/website_content_api.php — JSON actions for website_content.php (admin only)

if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['success' => false, 'error' => $msg], $code); }

/* ── Access: signed-in admins only ── adjust the session keys if yours differ */
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') fail('Admins only. Please sign in again.', 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);
if (empty($_SESSION['site_csrf']) || !hash_equals($_SESSION['site_csrf'], (string)($_POST['csrf'] ?? ''))) {
    fail('Your session expired. Reload the page and try again.', 419);
}

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/site_content.php';

try {
    $pdo = getDB();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    siteEnsureTables($pdo);
} catch (Throwable $ex) {
    error_log('website_content_api: ' . $ex->getMessage());
    fail('Could not connect to the database.', 500);
}

$uid    = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');
$str    = fn(string $k, int $max = 65535) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);

/* Move a row up/down within its group by swapping with its neighbour */
function moveRow(PDO $pdo, string $table, int $id, string $dir, string $groupSql = '', array $groupArgs = []): void {
    $where = $groupSql ? "WHERE $groupSql" : '';
    $st = $pdo->prepare("SELECT id FROM $table $where ORDER BY sort_order, id");
    $st->execute($groupArgs);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $i = array_search($id, array_map('intval', $ids), true);
    if ($i === false) fail('Item not found.', 404);
    $j = $dir === 'up' ? $i - 1 : $i + 1;
    if ($j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $up = $pdo->prepare("UPDATE $table SET sort_order = ? WHERE id = ?");
    $pdo->beginTransaction();
    foreach ($ids as $n => $rowId) $up->execute([$n + 1, $rowId]);
    $pdo->commit();
}

try {
    switch ($action) {

    /* ───────── Load everything for the page ───────── */
    case 'load':
        out([
            'success'    => true,
            'settings'   => siteSettings($pdo),
            'fields'     => siteSettingFields(),
            'highlights' => siteHighlights($pdo, false),
            'value'      => siteListItems($pdo, 'value', false),
            'service'    => siteListItems($pdo, 'service', false),
        ]);

    /* ───────── Page text / contact / links ───────── */
    case 'save_settings':
        $fields = siteSettingFields();
        $save = [];
        foreach ($fields as $key => [$label, $type]) {
            if ($type === 'image') continue;
            if (!array_key_exists($key, $_POST)) continue;
            $val = $str($key, $type === 'textarea' ? 5000 : 1000);
            if ($val === '' && $type !== 'url') fail("“{$label}” can't be empty.");
            if ($type === 'icon'  && !siteValidIcon($val)) fail("“{$label}” must be a Bootstrap icon name like bi-bank.");
            if ($type === 'url'   && !siteValidUrl($val)) fail("“{$label}” must be a full link starting with https://");
            if ($type === 'email' && !filter_var($val, FILTER_VALIDATE_EMAIL)) fail("“{$label}” is not a valid email.");
            if ($type === 'map'   && strpos($val, 'https://www.google.com/maps/embed') !== 0) {
                fail('The map link must start with https://www.google.com/maps/embed (Google Maps → Share → Embed a map → copy the src link).');
            }
            $save[$key] = $val;
        }

        $oldHero = null;
        if (!empty($_FILES['hero_image']) && $_FILES['hero_image']['error'] !== UPLOAD_ERR_NO_FILE) {
            $oldHero = siteSettings($pdo)['hero_image'];
            $save['hero_image'] = siteSaveUpload($_FILES['hero_image']);
        }

        $st = $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value, updated_by) VALUES (?,?,?)
                             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)");
        $pdo->beginTransaction();
        foreach ($save as $k => $v) $st->execute([$k, $v, $uid]);
        $pdo->commit();
        if ($oldHero && $oldHero !== ($save['hero_image'] ?? '')) siteDeleteUpload($oldHero);
        out(['success' => true, 'settings' => siteSettings($pdo)]);

    /* ───────── Community highlight cards ───────── */
    case 'save_highlight':
        $id    = (int)($_POST['id'] ?? 0);
        $title = $str('title', 255);
        $desc  = $str('description', 5000);
        $link  = $str('link_url', 1000);
        $active = !empty($_POST['is_active']) ? 1 : 0;
        if ($title === '') fail('Please enter a title.');
        if ($desc === '')  fail('Please enter a description.');
        if (!siteValidUrl($link)) fail('The link must be a full link starting with https://');

        $old = null;
        if ($id) {
            $st = $pdo->prepare("SELECT * FROM site_highlights WHERE id = ?");
            $st->execute([$id]);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if (!$old) fail('This card no longer exists.', 404);
        }

        $image = $old['image_path'] ?? '';
        $hasFile = !empty($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE;
        $imported = $str('imported_image', 255);
        $importedOk = $imported !== ''
            && preg_match('#^' . preg_quote(SITE_UPLOAD_DIR, '#') . '/[0-9]{8}-fb-[a-f0-9]{16}\.(jpg|png|webp)$#', $imported)
            && is_file(dirname(__DIR__, 2) . '/' . $imported);
        if ($hasFile) {
            $image = siteSaveUpload($_FILES['image']);
            if ($importedOk) siteDeleteUpload($imported);       // chose their own photo instead
        } elseif ($importedOk) {
            $image = $imported;                                  // photo downloaded from Facebook
            $hasFile = true;                                     // so the old photo gets cleaned up below
        }
        if (!$id && $image === '') fail('Please choose a photo for the new card.');

        if ($id) {
            $pdo->prepare("UPDATE site_highlights SET title=?, description=?, link_url=?, image_path=?, is_active=? WHERE id=?")
                ->execute([$title, $desc, $link, $image, $active, $id]);
            if ($hasFile && $old['image_path'] !== $image) siteDeleteUpload($old['image_path']);
        } else {
            // New cards go first, so the newest post shows at the top
            $pdo->exec("UPDATE site_highlights SET sort_order = sort_order + 1");
            $pdo->prepare("INSERT INTO site_highlights (title, description, link_url, image_path, sort_order, is_active) VALUES (?,?,?,?,1,?)")
                ->execute([$title, $desc, $link, $image, $active]);
        }
        out(['success' => true, 'highlights' => siteHighlights($pdo, false)]);

    case 'toggle_highlight':
        $pdo->prepare("UPDATE site_highlights SET is_active = 1 - is_active WHERE id = ?")->execute([(int)($_POST['id'] ?? 0)]);
        out(['success' => true, 'highlights' => siteHighlights($pdo, false)]);

    case 'move_highlight':
        moveRow($pdo, 'site_highlights', (int)($_POST['id'] ?? 0), $str('dir', 4));
        out(['success' => true, 'highlights' => siteHighlights($pdo, false)]);

    case 'delete_highlight':
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT image_path FROM site_highlights WHERE id = ?");
        $st->execute([$id]);
        $img = $st->fetchColumn();
        if ($img === false) fail('This card no longer exists.', 404);
        $pdo->prepare("DELETE FROM site_highlights WHERE id = ?")->execute([$id]);
        siteDeleteUpload((string)$img);
        out(['success' => true, 'highlights' => siteHighlights($pdo, false)]);

    /* ───────── Core Values / Social Services tiles ───────── */
    case 'save_item':
        $id    = (int)($_POST['id'] ?? 0);
        $type  = $str('list_type', 20);
        $label = $str('label', 255);
        $icon  = $str('icon', 64);
        $link  = $str('link_url', 500);
        $active = !empty($_POST['is_active']) ? 1 : 0;
        if (!in_array($type, ['value', 'service'], true)) fail('Unknown list.');
        if ($label === '') fail('Please enter a name.');
        if (!siteValidIcon($icon)) fail('The icon must be a Bootstrap icon name like bi-heart-pulse.');
        if ($type === 'value') $link = '';
        if (!siteValidUrl($link, true)) fail('The link must be a page like services.php?s=medicine or a full https:// link.');

        if ($id) {
            $st = $pdo->prepare("UPDATE site_list_items SET label=?, icon=?, link_url=?, is_active=? WHERE id=? AND list_type=?");
            $st->execute([$label, $icon, $link, $active, $id, $type]);
        } else {
            $max = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0) FROM site_list_items WHERE list_type = ?");
            $max->execute([$type]);
            $pdo->prepare("INSERT INTO site_list_items (list_type, label, icon, link_url, sort_order, is_active) VALUES (?,?,?,?,?,?)")
                ->execute([$type, $label, $icon, $link, (int)$max->fetchColumn() + 1, $active]);
        }
        out(['success' => true, 'list_type' => $type, 'items' => siteListItems($pdo, $type, false)]);

    case 'move_item':
    case 'toggle_item':
    case 'delete_item':
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT list_type FROM site_list_items WHERE id = ?");
        $st->execute([$id]);
        $type = $st->fetchColumn();
        if ($type === false) fail('Item not found.', 404);
        if ($action === 'move_item')   moveRow($pdo, 'site_list_items', $id, $str('dir', 4), 'list_type = ?', [$type]);
        if ($action === 'toggle_item') $pdo->prepare("UPDATE site_list_items SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
        if ($action === 'delete_item') $pdo->prepare("DELETE FROM site_list_items WHERE id = ?")->execute([$id]);
        out(['success' => true, 'list_type' => $type, 'items' => siteListItems($pdo, $type, false)]);

    /* ───────── Import from Facebook ───────── */
    case 'fb_posts':
        if (!siteFbReady()) {
            out(['success' => false, 'setup' => true,
                 'error' => 'Facebook import is not set up yet. Fill in includes/fb_config.php (the steps are written inside that file).']);
        }
        $cfg = siteFbConfig();
        $params = ['fields' => 'id,message,full_picture,permalink_url,created_time', 'limit' => 12];
        $after = $str('after', 500);
        if ($after !== '' && preg_match('/^[A-Za-z0-9_\-=]+$/', $after)) $params['after'] = $after;
        $res = siteFbGet($cfg['page_id'] . '/posts', $params);

        // Which posts are already on the website (same link)?
        $have = array_flip($pdo->query("SELECT link_url FROM site_highlights WHERE link_url <> ''")->fetchAll(PDO::FETCH_COLUMN));
        $posts = [];
        foreach (($res['data'] ?? []) as $p) {
            $msg = (string)($p['message'] ?? '');
            if ($msg === '' && empty($p['full_picture'])) continue;          // nothing to import
            [$title, $desc] = siteFbSplit($msg);
            $link = (string)($p['permalink_url'] ?? '');
            $posts[] = [
                'id'       => (string)$p['id'],
                'title'    => $title !== '' ? $title : '(photo post, no text)',
                'text'     => mb_substr($msg, 0, 300),
                'picture'  => (string)($p['full_picture'] ?? ''),
                'date'     => isset($p['created_time']) ? date('M j, Y', strtotime($p['created_time'])) : '',
                'imported' => $link !== '' && isset($have[$link]),
            ];
        }
        $next = (!empty($res['paging']['next']) && !empty($res['paging']['cursors']['after'])) ? $res['paging']['cursors']['after'] : '';
        out(['success' => true, 'posts' => $posts, 'after' => $next]);

    case 'fb_import':
        if (!siteFbReady()) fail('Facebook import is not set up yet. Fill in includes/fb_config.php.');
        $postId = $str('post_id', 100);
        if (!preg_match('/^[0-9]+(_[0-9]+)?$/', $postId)) fail('Unknown Facebook post.');
        $p = siteFbGet($postId, ['fields' => 'id,message,full_picture,permalink_url,created_time']);
        [$title, $desc] = siteFbSplit((string)($p['message'] ?? ''));
        $image = !empty($p['full_picture']) ? siteSaveRemoteImage((string)$p['full_picture']) : '';
        out(['success' => true, 'post' => [
            'title'       => $title,
            'description' => $desc,
            'link_url'    => (string)($p['permalink_url'] ?? ''),
            'image_path'  => $image,
        ]]);

    default:
        fail('Unknown action.');
    }
} catch (PDOException $ex) {              // (PDOException is a RuntimeException — keep this first)
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('website_content_api: ' . $ex->getMessage());
    fail('A database error stopped the save. Please try again.', 500);
} catch (RuntimeException $ex) {          // readable upload errors
    if ($pdo->inTransaction()) $pdo->rollBack();
    fail($ex->getMessage());
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('website_content_api: ' . $ex->getMessage());
    fail('Something went wrong while saving. Please try again.', 500);
}