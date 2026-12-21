<?php
// includes/site_content.php — Website content for the public landing page (index.php, records.php).
// Content lives in 3 tables (created automatically by the admin page):
//   site_settings   — single values (hero text, contact info, links...)
//   site_highlights — "In the community" cards (title, description, Facebook link, photo)
//   site_list_items — Core Values and Social Services tiles
// If the tables don't exist yet or the database is down, the built-in defaults below are shown.

const SITE_UPLOAD_DIR = 'assets/lip/uploads';      // relative to the web root (modules/)
const SITE_MAX_UPLOAD = 5 * 1024 * 1024;           // 5 MB

/* ───────────────────────── Defaults (the content index.php had before) ───────────────────────── */

function siteDefaultSettings(): array {
    return [
        'hero_heading'    => 'Leading with integrity and passion',
        'hero_subtext'    => 'House Minority Leader & 4Ps Partylist Representative.',
        'hero_image'      => 'assets/img/cong_nonoy.png',
        'feat1_icon'      => 'bi-file-earmark-text',
        'feat1_title'     => '166 Bills Authored',
        'feat1_text'      => 'Principal-authored legislation.',
        'feat2_icon'      => 'bi-bank',
        'feat2_title'     => '20 Laws Enacted',
        'feat2_text'      => 'Signed into law.',
        'feat3_icon'      => 'bi-buildings',
        'feat3_title'     => '120 Projects',
        'feat3_text'      => 'Delivered across Eastern Samar.',
        'lead_text'       => 'Eastern Samar Household is the official page of Cong. Marcelino "Nonoy" Libanan, with social services for the people of Eastern Samar and secure staff access to the household registry.',
        'gallery_heading' => 'Leading with integrity and passion',
        'map_embed_url'   => 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d4417.123!2d125.438633!3d11.615653!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x3308e4575e7de243%3A0x73671d688f1d2221!2sBaybay%20Blvd%2C%20City%20of%20Borongan%2C%20Eastern%20Samar!5e0!3m2!1sen!2sph!4v1700000000000!5m2!1sen!2sph',
        'contact_address' => 'Baybay 5 Boulevard, Borongan City, Eastern Samar',
        'contact_phone'   => '+63',
        'contact_email'   => 'info@mclcares.com',
        'facebook_url'    => 'https://www.facebook.com/NonoyLibanan',
        'youtube_url'     => 'https://www.youtube.com/@4pspartylist889',
        'footer_text'     => 'Stay informed and engaged by following our social media for updates and insights on policies that impact you. Join the conversation and be part of the movement driving positive change in our community!',
    ];
}

// Form layout for the admin page: key => [label, type, group]
// type: text | textarea | url | email | icon | map | image
function siteSettingFields(): array {
    return [
        'hero_heading'    => ['Hero heading', 'text', 'Hero'],
        'hero_subtext'    => ['Hero sub-text', 'text', 'Hero'],
        'hero_image'      => ['Hero photo (also used as the small author photo)', 'image', 'Hero'],
        'feat1_icon'      => ['Box 1 icon', 'icon', 'Highlight boxes under the hero'],
        'feat1_title'     => ['Box 1 title', 'text', 'Highlight boxes under the hero'],
        'feat1_text'      => ['Box 1 text', 'text', 'Highlight boxes under the hero'],
        'feat2_icon'      => ['Box 2 icon', 'icon', 'Highlight boxes under the hero'],
        'feat2_title'     => ['Box 2 title', 'text', 'Highlight boxes under the hero'],
        'feat2_text'      => ['Box 2 text', 'text', 'Highlight boxes under the hero'],
        'feat3_icon'      => ['Box 3 icon', 'icon', 'Highlight boxes under the hero'],
        'feat3_title'     => ['Box 3 title', 'text', 'Highlight boxes under the hero'],
        'feat3_text'      => ['Box 3 text', 'text', 'Highlight boxes under the hero'],
        'lead_text'       => ['Intro paragraph', 'textarea', 'Page text'],
        'gallery_heading' => ['Community section heading', 'text', 'Page text'],
        'map_embed_url'   => ['Google Maps embed link (starts with https://www.google.com/maps/embed)', 'map', 'Contact'],
        'contact_address' => ['Office address', 'text', 'Contact'],
        'contact_phone'   => ['Phone', 'text', 'Contact'],
        'contact_email'   => ['Email', 'email', 'Contact'],
        'facebook_url'    => ['Facebook link', 'url', 'Social links'],
        'youtube_url'     => ['YouTube link', 'url', 'Social links'],
        'footer_text'     => ['Footer text', 'textarea', 'Social links'],
    ];
}

function siteDefaultHighlightRows(): array {
    return [
        ['Conversion of Eastern Samar Provincial Hospital (ESPH) to tertiary hospital',
         'Matagumpay na naaprubahan ng Committee on Health sa Kongreso ang ating panukalang batas na naglalayong gawing isang tertiary hospital ang Eastern Samar Provincial Hospital (ESPH) at tatawaging Eastern Samar Training and Regional Medical Center.',
         'https://www.facebook.com/NonoyLibanan/posts/pfbid0J43eqvgDL5EK9ogJC79jgJn9N6taxkkDUMwuiMAvKPtXZaoBwBAZAGMYFACGSzdel'],
        ['Scholarship Grant sa ilalim ng SMART grant program ng CHED',
         'Nais kong batiin at pasalamatan si Shyla Karylie Cabrera sa kanyang obra na ibinigay sa akin, isang 3rd-year Political Science student sa Eastern Samar State University.',
         'https://www.facebook.com/NonoyLibanan/posts/pfbid034DMHj7DUnqgTotkrMx1fLyaC5DWZgJy58388rzkeNziDgDojv1wcugjJfP7wPM2Fl'],
        ['Maslog, Eastern Samar Medical Outreach',
         'Katuwang and 1Life, DOH, at ang LGU Maslog, sa ika-9 na araw, dumayo tayo sa bayan ng Maslog, 352 po na ating mga kababayan doon ang nabigyan ng libreng serbisyo medical.',
         'https://www.facebook.com/NonoyLibanan/posts/pfbid0mzPyWugMYorVyvzsYSUFjKPJzPMbb6Es7MC9VfNDjMAepM9CCiBzBtiue929ngUxl'],
        ['Balangkayan, Eastern Samar construction of seawall',
         'Pinangunahan natin ang ginawang Groundbreaking Ceremony sa bayan ng Balangkayan, Eastern Samar para sa construction of seawall na may habang 356.317 meters at nagkakahalaga ng ₱50-Million.',
         'https://www.facebook.com/NonoyLibanan/posts/pfbid0Z3goZ1Gfn4HqyVqsscyF1P4aWdGPQrf9Mq12KhzctjczxLPhEDvD7yYkL6YoiUvHl'],
        ['Pagbibigay Pugay sa mga Atletang Estehanon',
         'Binigyang pugay natin ang ating mga kampeon sa EVRAA 2024, ang team ng Kidlat Este Football (Secondary Boys) at Futsal (Secondary Girls) na parehong nagmula sa Taft National Highschool. Nag host tayo ng lunch sa kanila at binigyan ng Certificate of Appreciation bilang pagkilala sa kanilang pagpupunyagi. Saludo ako sa inyong lahat!',
         'https://www.facebook.com/NonoyLibanan/posts/pfbid02JaJAQqqd4P99v5GM8K7uCaqMqAtVt24r7C44iQrMQbCYochkL4VQ66Ny4EYYorBnl'],
        ['Tulong Pinansyal 1300+ na mga Benepisyaryo sa Bayan ng Oras',
         'Katuwang ang Department of Social Welfare and Development (DSWD), matagumpay po nating naipamahagi ang tulong pinansyal para sa mahigit 1300 na mga benepisyaryo sa bayan ng Oras, Eastern Samar. Ang bawat isa ay nakatanggap ng ₱3,000 halaga ng ayuda na pinondohan ng ating tanggapan.',
         'https://www.facebook.com/NonoyLibanan/posts/pfbid0fGqxVEBMty2DERz42ouTCG5NC2XtDs18yTKq6juCbMs4h3961mbGK1DYUcZcE7SKl'],
    ];
}

// The old photos were assets/lip/img-1 ... img-6 (any extension)
function siteLegacyImage(int $n): string {
    $f = glob(dirname(__DIR__) . "/assets/lip/img-$n.*");
    return $f ? 'assets/lip/' . basename($f[0]) : '';
}

function siteDefaultHighlights(): array {
    $out = [];
    foreach (siteDefaultHighlightRows() as $i => $r) {
        $out[] = ['id' => 0, 'title' => $r[0], 'description' => $r[1], 'link_url' => $r[2],
                  'image_path' => siteLegacyImage($i + 1), 'sort_order' => $i + 1, 'is_active' => 1];
    }
    return $out;
}

function siteDefaultListItems(string $type): array {
    $lists = [
        'value' => [
            ['Integrity Champion', 'bi-shield-check', ''],
            ['Governance Advocate', 'bi-bank', ''],
            ['Public Service Exemplar', 'bi-award', ''],
            ['Justice Defender', 'bi-hammer', ''],
            ['Legislative Leader', 'bi-journal-text', ''],
            ['Community Empowerment Advocate', 'bi-people', ''],
        ],
        'service' => [
            ['Medicine Assistance', 'bi-capsule', 'services.php?s=medicine'],
            ['Hospital Bill Assistance', 'bi-hospital', 'services.php?s=hospital-bill'],
            ['Laboratory Assistance', 'bi-clipboard2-pulse', 'services.php?s=laboratory'],
            ['Funeral / Burial Assistance', 'bi-flower1', 'services.php?s=funeral'],
            ['Chemo, Dialysis & PT Assistance', 'bi-heart-pulse', 'services.php?s=dialysis'],
            ['Assistance to Indigent Patients', 'bi-people', 'services.php?s=indigent'],
        ],
    ];
    $out = [];
    foreach ($lists[$type] ?? [] as $i => $r) {
        $out[] = ['id' => 0, 'list_type' => $type, 'label' => $r[0], 'icon' => $r[1],
                  'link_url' => $r[2], 'sort_order' => $i + 1, 'is_active' => 1];
    }
    return $out;
}

/* ───────────────────────── Tables + first-time copy of the defaults ───────────────────────── */

function siteEnsureTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_settings (
        setting_key   VARCHAR(64) NOT NULL PRIMARY KEY,
        setting_value TEXT NOT NULL,
        updated_by    INT NULL,
        updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS site_highlights (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        title       VARCHAR(255) NOT NULL,
        description TEXT NOT NULL,
        link_url    VARCHAR(1000) NOT NULL DEFAULT '',
        image_path  VARCHAR(255) NOT NULL DEFAULT '',
        sort_order  INT NOT NULL DEFAULT 0,
        is_active   TINYINT(1) NOT NULL DEFAULT 1,
        created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_sort (is_active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS site_list_items (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        list_type  VARCHAR(20) NOT NULL,
        label      VARCHAR(255) NOT NULL,
        icon       VARCHAR(64) NOT NULL DEFAULT 'bi-circle',
        link_url   VARCHAR(500) NOT NULL DEFAULT '',
        sort_order INT NOT NULL DEFAULT 0,
        is_active  TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_type (list_type, is_active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Copy the old hard-coded content in once, so the site looks the same on day one.
    // The '_seeded' flag stops it from coming back if an admin later deletes everything.
    $seeded = $pdo->query("SELECT 1 FROM site_settings WHERE setting_key = '_seeded'")->fetchColumn();
    if ($seeded) return;

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT INTO site_highlights (title, description, link_url, image_path, sort_order) VALUES (?,?,?,?,?)");
        foreach (siteDefaultHighlights() as $h) {
            $ins->execute([$h['title'], $h['description'], $h['link_url'], $h['image_path'], $h['sort_order']]);
        }
        $ins = $pdo->prepare("INSERT INTO site_list_items (list_type, label, icon, link_url, sort_order) VALUES (?,?,?,?,?)");
        foreach (['value', 'service'] as $t) {
            foreach (siteDefaultListItems($t) as $r) {
                $ins->execute([$t, $r['label'], $r['icon'], $r['link_url'], $r['sort_order']]);
            }
        }
        $pdo->exec("INSERT INTO site_settings (setting_key, setting_value) VALUES ('_seeded', '1')");
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/* ───────────────────────── Reading (public page) — never throws ───────────────────────── */

function siteSettings(?PDO $pdo): array {
    $s = siteDefaultSettings();
    if (!$pdo) return $s;
    try {
        foreach ($pdo->query("SELECT setting_key, setting_value FROM site_settings") as $r) {
            if (array_key_exists($r['setting_key'], $s)) $s[$r['setting_key']] = $r['setting_value'];
        }
    } catch (Throwable $ex) { /* table not created yet → defaults */ }
    return $s;
}

function siteHighlights(?PDO $pdo, bool $activeOnly = true, ?int $limit = null): array {
    if (!$pdo) return $limit ? array_slice(siteDefaultHighlights(), 0, $limit) : siteDefaultHighlights();
    try {
        $sql = "SELECT * FROM site_highlights" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY sort_order, id";
        if ($limit) $sql .= " LIMIT " . (int)$limit;
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        return $limit ? array_slice(siteDefaultHighlights(), 0, $limit) : siteDefaultHighlights();
    }
}

function siteListItems(?PDO $pdo, string $type, bool $activeOnly = true): array {
    if (!$pdo) return siteDefaultListItems($type);
    try {
        $st = $pdo->prepare("SELECT * FROM site_list_items WHERE list_type = ?" . ($activeOnly ? " AND is_active = 1" : "") . " ORDER BY sort_order, id");
        $st->execute([$type]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        return siteDefaultListItems($type);
    }
}

/* ───────────────────────── Validation + uploads (admin) ───────────────────────── */

function siteValidIcon(string $icon): bool {
    return (bool)preg_match('/^bi-[a-z0-9-]{1,50}$/', $icon);
}

// Full http(s) link, or (when $allowRelative) a same-site path like services.php?s=x or /records.php
function siteValidUrl(string $url, bool $allowRelative = false): bool {
    if ($url === '') return true;
    if (preg_match('#^https?://#i', $url)) return filter_var($url, FILTER_VALIDATE_URL) !== false;
    return $allowRelative && preg_match('#^/?[A-Za-z0-9_\-./]+(\?[A-Za-z0-9_\-=&.%]*)?(\#[A-Za-z0-9_\-]*)?$#', $url) && strpos($url, '..') === false;
}

// Saves an uploaded photo; returns its path relative to the web root. Throws RuntimeException with a readable message.
function siteSaveUpload(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $msg = [UPLOAD_ERR_INI_SIZE => 'The photo is larger than the server allows.',
                UPLOAD_ERR_FORM_SIZE => 'The photo is too large.',
                UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.'][$file['error']] ?? 'Upload failed.';
        throw new RuntimeException($msg);
    }
    if ($file['size'] > SITE_MAX_UPLOAD) throw new RuntimeException('The photo must be 5 MB or smaller.');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || !@getimagesize($file['tmp_name'])) throw new RuntimeException('Please upload a JPG, PNG or WebP photo.');

    $dir = dirname(__DIR__) . '/' . SITE_UPLOAD_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('The upload folder could not be created.');

    $name = date('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], "$dir/$name")) throw new RuntimeException('The photo could not be saved.');
    return SITE_UPLOAD_DIR . '/' . $name;
}

// Deletes a photo only if it was uploaded through this page (never the original assets).
function siteDeleteUpload(string $path): void {
    if (strpos($path, SITE_UPLOAD_DIR . '/') !== 0) return;
    $dir  = realpath(dirname(__DIR__) . '/' . SITE_UPLOAD_DIR);
    $file = realpath(dirname(__DIR__) . '/' . $path);
    if ($dir && $file && strpos($file, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($file)) @unlink($file);
}

/* ───────────────────────── Facebook import (Pages API) ─────────────────────────
   Settings live in includes/fb_config.php (page_id + page_token). Nothing here
   ever sends the token to the browser.                                          */

function siteFbConfig(): array {
    $f = __DIR__ . '/fb_config.php';
    $c = is_file($f) ? (array)(include $f) : [];
    return [
        'page_id' => trim((string)($c['page_id'] ?? '')),
        'token'   => trim((string)($c['page_token'] ?? '')),
        'version' => preg_match('/^v\d+\.\d+$/', (string)($c['graph_version'] ?? '')) ? $c['graph_version'] : 'v24.0',
        'base'    => rtrim((string)($c['graph_base'] ?? 'https://graph.facebook.com'), '/'),
    ];
}

function siteFbReady(): bool {
    $c = siteFbConfig();
    return $c['page_id'] !== '' && $c['token'] !== ''
        && stripos($c['token'], 'PASTE') === false && stripos($c['page_id'], 'PASTE') === false;
}

// Small HTTP GET (cURL if available, otherwise streams). Returns [status, body].
function siteHttpGet(string $url, int $maxBytes = 2000000, int $timeout = 20): array {
    if (function_exists('curl_init')) {
        $body = ''; $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS=> CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => 'MCLCares-Website/1.0',
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, &$tooBig, $maxBytes) {
                $body .= $chunk;
                if (strlen($body) > $maxBytes) { $tooBig = true; return 0; }   // stop the download
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno  = curl_errno($ch);
        curl_close($ch);
        if ($tooBig) throw new RuntimeException('The file is too large.');
        if ($errno && $status === 0) throw new RuntimeException('Could not reach Facebook. Check the server\'s internet connection.');
        return [$status, $body];
    }
    if (!ini_get('allow_url_fopen')) throw new RuntimeException('This server can\'t make outside requests (cURL is not installed).');
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'user_agent' => 'MCLCares-Website/1.0']]);
    $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
    if ($body === false) throw new RuntimeException('Could not reach Facebook. Check the server\'s internet connection.');
    if (strlen($body) > $maxBytes) throw new RuntimeException('The file is too large.');
    $status = 0;
    foreach (($http_response_header ?? []) as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    return [$status, $body];
}

// GET from the Graph API with the Page token. Throws RuntimeException with a readable message.
function siteFbGet(string $path, array $params = []): array {
    $c = siteFbConfig();
    $params['access_token'] = $c['token'];
    $url = $c['base'] . '/' . $c['version'] . '/' . ltrim($path, '/') . '?' . http_build_query($params);
    [$status, $body] = siteHttpGet($url);
    $data = json_decode($body, true);
    if (!is_array($data)) throw new RuntimeException('Facebook sent an unexpected reply. Please try again.');
    if (isset($data['error'])) {
        $code = (int)($data['error']['code'] ?? 0);
        if ($code === 190) throw new RuntimeException('The Facebook token has expired or is no longer valid. Create a new one (see includes/fb_config.php).');
        if (in_array($code, [10, 200, 283], true)) throw new RuntimeException('The Facebook token is missing a permission (pages_read_engagement). Create a new one (see includes/fb_config.php).');
        if (in_array($code, [4, 17, 32, 613], true)) throw new RuntimeException('Facebook is limiting requests right now. Wait a few minutes and try again.');
        if ($code === 100) throw new RuntimeException('Facebook couldn\'t find that Page or post. Check page_id in includes/fb_config.php.');
        throw new RuntimeException('Facebook error: ' . mb_substr((string)($data['error']['message'] ?? 'unknown'), 0, 200));
    }
    if ($status >= 400) throw new RuntimeException('Facebook returned an error (HTTP ' . $status . ').');
    return $data;
}

// Post text → [title, description]. Title = first line (shortened), description = the rest (or everything).
function siteFbSplit(string $message): array {
    $text  = trim(str_replace(["\r\n", "\r"], "\n", $message));
    if ($text === '') return ['', ''];
    $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
    $title = $lines[0];
    $rest  = trim(implode("\n", array_slice($lines, 1)));

    if (mb_strlen($title) > 150) {
        // Long first line: end the title at the first sentence, else at a word near 120 chars
        if (preg_match('/^(.{30,150}?[.!?])\s/u', $title, $m)) {
            $title = $m[1];
        } else {
            $cut = mb_substr($title, 0, 120);
            $sp  = mb_strrpos($cut, ' ');
            $title = rtrim(mb_substr($cut, 0, $sp ?: 120), ' ,;:-') . '…';
        }
        $rest = $text;   // keep the whole post as the description
    }
    if ($rest === '') $rest = $text;
    return [mb_substr($title, 0, 255), mb_substr($rest, 0, 5000)];
}

// Downloads a Facebook photo (fbcdn.net) into the uploads folder. Returns its path relative to the web root.
function siteSaveRemoteImage(string $url): string {
    $p = parse_url($url);
    $host = strtolower($p['host'] ?? '');
    $okHost = (bool)preg_match('/(^|\.)(fbcdn\.net|facebook\.com|fbsbx\.com)$/', $host)
           || (defined('SITE_FB_TEST_HOST') && $host === SITE_FB_TEST_HOST);   // only for local testing
    if (($p['scheme'] ?? '') !== 'https' && !defined('SITE_FB_TEST_HOST')) throw new RuntimeException('The photo link is not secure.');
    if (!$okHost) throw new RuntimeException('The photo is not from Facebook, so it was not downloaded.');

    [$status, $bytes] = siteHttpGet($url, 8 * 1024 * 1024, 30);
    if ($status >= 400 || $bytes === '') throw new RuntimeException('The photo could not be downloaded from Facebook.');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || !@getimagesizefromstring($bytes)) throw new RuntimeException('Facebook sent a photo in a format this site can\'t use.');

    $dir = dirname(__DIR__) . '/' . SITE_UPLOAD_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('The upload folder could not be created.');
    $name = date('Ymd') . '-fb-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (file_put_contents("$dir/$name", $bytes) === false) throw new RuntimeException('The photo could not be saved.');
    return SITE_UPLOAD_DIR . '/' . $name;
}