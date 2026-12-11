<?php
/* ============================================================
   Image library + Official Photography Gallery (/photos)

   Implements the "Google Images SEO Developer Guide" (Dec 2026):

   - Every image uploaded through the site is stored under a DESCRIPTIVE, lowercase,
     hyphenated file name (subject-context-event-year.ext) - never only a random id.
   - Uploads are optimized automatically (resized, re-encoded as WebP, responsive
     800/480-wide variants for srcset); the untouched original is kept, privately.
   - Each image has editable metadata: alt text, caption, description, credit, rights,
     date, category. Those live in `site_images`, one row per uploaded image.
   - URLs are stable: a published file is never renamed, replaced or deleted, so the
     address Google already knows keeps working. (Removing an image from the library
     removes its record, not the file.)
   - The subset marked in_gallery + published is the public /photos gallery, and feeds
     /image-sitemap.xml (image-sitemap.php).

   Loaded by api/index.php after lib.php.
   ============================================================ */

declare(strict_types=1);

/** The six gallery categories required by the brief. key => [label, one-line description]. */
function images_categories(): array
{
    return [
        'executive-portraits'     => ['Executive portraits', 'Official headshots and professional portraits'],
        'awards-recognitions'     => ['Awards & recognitions', 'Documented ceremonies and recognitions'],
        'community-leadership'    => ['Community leadership', 'Actual charitable initiatives and volunteer work'],
        'technology-innovation'   => ['Technology & innovation', 'Product demonstrations and installations'],
        'media-speaking'          => ['Media & speaking', 'Actual interviews, panels and appearances'],
        'strategic-collaborations' => ['Strategic collaborations', 'Authorized photographs of genuine relationships'],
    ];
}

const IMG_MAX_LONG_SIDE = 2000;           // px - the stored "main" file is never larger than this
const IMG_VARIANT_WIDTHS = [480, 960];    // responsive copies for srcset (only made when smaller than main)
const IMG_MAX_PIXELS = 40000000;          // above this GD could exhaust memory: store untouched instead

function images_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS site_images (
                id INT AUTO_INCREMENT PRIMARY KEY,
                url VARCHAR(255) NOT NULL,
                filename VARCHAR(190) NOT NULL,
                original_name VARCHAR(255) DEFAULT NULL,
                original_path VARCHAR(255) DEFAULT NULL,
                variants TEXT DEFAULT NULL,
                mime VARCHAR(40) DEFAULT NULL,
                width INT DEFAULT NULL,
                height INT DEFAULT NULL,
                bytes INT DEFAULT NULL,
                original_bytes INT DEFAULT NULL,
                title VARCHAR(200) DEFAULT NULL,
                alt_text VARCHAR(300) DEFAULT NULL,
                caption VARCHAR(400) DEFAULT NULL,
                description TEXT DEFAULT NULL,
                credit VARCHAR(200) DEFAULT NULL,
                rights VARCHAR(200) DEFAULT NULL,
                taken_date DATE DEFAULT NULL,
                category VARCHAR(40) DEFAULT NULL,
                in_gallery TINYINT(1) NOT NULL DEFAULT 0,
                status VARCHAR(12) NOT NULL DEFAULT 'draft',
                authentic_confirmed TINYINT(1) NOT NULL DEFAULT 0,
                sort_order INT NOT NULL DEFAULT 0,
                name_generic TINYINT(1) NOT NULL DEFAULT 0,
                uploaded_by INT DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_site_images_url (url),
                KEY idx_site_images_gallery (in_gallery, status, category, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) { if (app_debug()) error_log('images_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

/* ---------------------------------------------------------------- naming */

/** "Frantz Coutard — MLK Visionary Award (2026)!" => "frantz-coutard-mlk-visionary-award-2026". */
function images_slug(string $s, int $max = 80): string
{
    $s = trim($s);
    if ($s === '') return '';
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false && $t !== '') $s = $t;
    }
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    return rtrim(substr($s, 0, $max), '-');
}

/**
 * Is this file name only a camera / export / placeholder name? "IMG_7858", "media-49772c499ba3c6a2",
 * "logo", "award-photo", "cover-final-v2", "Frantz-gallery1" are; "frantz-coutard-executive-portrait" is not.
 * A name is generic when nothing descriptive is left after dropping digits, hex ids, filler words
 * (img, photo, final, v2 ...) and the owner's own name.
 */
function images_is_generic_name(string $slug): bool
{
    if ($slug === '') return true;
    if (preg_match('/^[0-9a-f-]{12,}$/', $slug) === 1) return true;                // hash / uuid
    if (preg_match('/^(media|image|img|photo|pic)-[0-9a-f]{8,}/', $slug) === 1) return true;
    $filler = [
        'img', 'image', 'images', 'imag', 'dsc', 'dscn', 'dscf', 'pxl', 'pic', 'pics', 'pict', 'photo', 'photos', 'picture',
        'pictures', 'screenshot', 'screen', 'shot', 'capture', 'scan', 'untitled', 'unnamed', 'download', 'file', 'upload',
        'uploads', 'media', 'whatsapp', 'wa', 'logo', 'cover', 'banner', 'header', 'hero', 'thumb', 'thumbnail', 'final',
        'copy', 'new', 'old', 'test', 'tmp', 'temp', 'gallery', 'award', 'v', 'edit', 'edited', 'of', 'the', 'a', 'and',
        'frantz', 'coutard', 'fc', 'trendcatch',
    ];
    foreach (explode('-', $slug) as $tok) {
        $tok = preg_replace('/\d+/', '', $tok) ?? '';
        if ($tok === '' || in_array($tok, $filler, true)) continue;
        if (preg_match('/^[0-9a-f]{8,}$/', $tok) === 1) continue;
        return false;       // a real descriptive word is left
    }
    return true;
}

/** First free "$base.$ext" in $dir, adding -2, -3 ... when the name is taken. */
function images_unique_base(string $dir, string $base, array $exts): string
{
    $try = $base;
    $n = 1;
    while (true) {
        $taken = false;
        foreach ($exts as $e) { if (file_exists($dir . '/' . $try . '.' . $e)) { $taken = true; break; } }
        if (!$taken) return $try;
        $n++;
        $try = $base . '-' . $n;
        if ($n > 500) return $base . '-' . bin2hex(random_bytes(3));
    }
}

/* ------------------------------------------------------------ processing */

/**
 * Re-encode an uploaded picture as an optimized WebP (long side capped at IMG_MAX_LONG_SIDE),
 * write the 480/960-wide variants, and return what was written; null when GD cannot do it
 * (the caller then stores the file as it came).
 *
 * @return array{file:string,width:int,height:int,bytes:int,variants:list<array{w:int,file:string}>}|null
 */
function images_optimize(string $tmp, string $mime, string $dir, string $base): ?array
{
    if (!function_exists('imagewebp') || !function_exists('imagecreatefromjpeg')) return null;
    $info = @getimagesize($tmp);
    if (!$info || ($info[0] * $info[1]) > IMG_MAX_PIXELS) return null;
    @ini_set('memory_limit', '512M');
    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($tmp),
        'image/png'  => @imagecreatefrompng($tmp),
        'image/webp' => @imagecreatefromwebp($tmp),
        default      => false,
    };
    if (!$src) return null;

    // Phones store rotation in EXIF instead of rotating the pixels.
    if ($mime === 'image/jpeg' && function_exists('exif_read_data') && function_exists('imagerotate')) {
        $ex = @exif_read_data($tmp);
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) ($ex['Orientation'] ?? 1)] ?? 0;
        if ($angle !== 0) { $r = imagerotate($src, $angle, 0); if ($r) { imagedestroy($src); $src = $r; } }
    }
    if (function_exists('imagepalettetotruecolor')) imagepalettetotruecolor($src);

    $sw = imagesx($src);
    $sh = imagesy($src);
    $long = max($sw, $sh);
    $ratio = $long > IMG_MAX_LONG_SIDE ? IMG_MAX_LONG_SIDE / $long : 1.0;
    $mw = max(1, (int) round($sw * $ratio));
    $mh = max(1, (int) round($sh * $ratio));

    $resize = static function ($img, int $tw, int $th) {
        $dst = imagecreatetruecolor($tw, $th);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $tw, $th, imagesx($img), imagesy($img));
        return $dst;
    };
    $write = static function ($img, string $path, bool $lossless) {
        imagesavealpha($img, true);
        $q = ($lossless && defined('IMG_WEBP_LOSSLESS')) ? IMG_WEBP_LOSSLESS : 82;
        return @imagewebp($img, $path, $q);
    };

    $origBytes = (int) @filesize($tmp);
    $main = ($ratio < 1.0) ? $resize($src, $mw, $mh) : $src;
    // Flat artwork (logos, screenshots) stays crisp when small enough to afford lossless.
    $lossless = $mime === 'image/png' && $origBytes < 300000;
    $mainFile = $base . '.webp';
    if (!$write($main, $dir . '/' . $mainFile, $lossless)) { imagedestroy($src); return null; }
    // A WebP that did not need resizing and got bigger on re-encode: keep the original bytes.
    if ($mime === 'image/webp' && $ratio === 1.0 && (int) filesize($dir . '/' . $mainFile) > $origBytes) {
        copy($tmp, $dir . '/' . $mainFile);
    }
    $out = ['file' => $mainFile, 'width' => $mw, 'height' => $mh, 'bytes' => (int) filesize($dir . '/' . $mainFile), 'variants' => []];

    foreach (IMG_VARIANT_WIDTHS as $vw) {
        if ($vw >= $mw * 0.9) continue;                 // not worth a copy that is almost as big
        $vh = max(1, (int) round($mh * $vw / $mw));
        $v = $resize($main, $vw, $vh);
        $vf = $base . '-' . $vw . 'w.webp';
        if ($write($v, $dir . '/' . $vf, false)) $out['variants'][] = ['w' => $vw, 'file' => $vf];
        imagedestroy($v);
    }
    if ($main !== $src) imagedestroy($main);
    imagedestroy($src);
    return $out;
}

/** The directory (and URL prefix) public uploads live in. */
function images_upload_dir(): string { return __DIR__ . '/uploads/media'; }
function images_upload_url(): string { return '/api/uploads/media/'; }

/**
 * Store one uploaded image: descriptive name, optimized copy + variants, private original,
 * and a `site_images` row. Sends a 422/500 itself on bad input, like media_store_uploaded_file.
 *
 * $opts: name (wanted file name, no extension), require_name (reject generic names -
 *        used by the photo gallery), meta (columns to fill: title, alt_text, caption, ...).
 *
 * @return array the new row (with `id`).
 */
function images_store_upload(array $f, array $opts = []): array
{
    images_ensure_schema();
    $mime = function_exists('mime_content_type') ? (string) mime_content_type($f['tmp_name']) : (string) ($f['type'] ?? '');
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime])) json(['error' => 'Only JPG, PNG or WebP images are allowed.'], 422);
    if (@getimagesize($f['tmp_name']) === false) json(['error' => 'That file is not a readable image.'], 422);

    $origName = (string) ($f['name'] ?? '');
    $base = images_slug((string) ($opts['name'] ?? ''));
    if ($base === '') $base = images_slug((string) pathinfo($origName, PATHINFO_FILENAME));
    $generic = images_is_generic_name($base);
    if ($generic) {
        if (!empty($opts['require_name'])) {
            json(['error' => 'Give this image a descriptive file name, e.g. "frantz-coutard-executive-portrait" (who/what, context, year). Names like "IMG_7858" or "photo1" are not allowed.'], 422);
        }
        // Not blocked (the site has many upload forms), but still readable, and flagged in the library.
        $base = 'frantz-coutard-image-' . date('Ym') . '-' . bin2hex(random_bytes(3));
    }

    $dir = images_upload_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) json(['error' => 'Could not create upload directory.'], 500);
    $base = images_unique_base($dir, $base, ['webp', 'jpg', 'png']);

    // The untouched original is kept (never served): "preserve originals in the media library".
    $origDir = __DIR__ . '/uploads/originals';
    $origRel = null;
    if (is_dir($origDir) || @mkdir($origDir, 0775, true)) {
        $guard = $origDir . '/.htaccess';
        if (!is_file($guard)) @file_put_contents($guard, "Require all denied\n");
        $origRel = $base . '.' . $exts[$mime];
        if (!@copy($f['tmp_name'], $origDir . '/' . $origRel)) $origRel = null;
    }

    $opt = images_optimize($f['tmp_name'], $mime, $dir, $base);
    if ($opt) {
        $file = $opt['file']; $w = $opt['width']; $h = $opt['height']; $bytes = $opt['bytes']; $variants = $opt['variants']; $outMime = 'image/webp';
    } else {
        // GD unavailable / image too large to decode safely: store as it came.
        $file = $base . '.' . $exts[$mime];
        $moved = is_uploaded_file($f['tmp_name']) ? move_uploaded_file($f['tmp_name'], $dir . '/' . $file) : copy($f['tmp_name'], $dir . '/' . $file);
        if (!$moved) json(['error' => 'Failed to save the uploaded file.'], 500);
        $dim = @getimagesize($dir . '/' . $file) ?: [0, 0];
        $w = (int) $dim[0]; $h = (int) $dim[1]; $bytes = (int) filesize($dir . '/' . $file); $variants = []; $outMime = $mime;
    }
    $variantRows = array_map(static fn($v) => ['w' => $v['w'], 'url' => images_upload_url() . $v['file']], $variants);

    $m = $opts['meta'] ?? [];
    $user = $opts['user_id'] ?? null;
    $stmt = db()->prepare(
        'INSERT INTO site_images (url, filename, original_name, original_path, variants, mime, width, height, bytes, original_bytes,
            title, alt_text, caption, description, credit, rights, taken_date, category, in_gallery, status, authentic_confirmed,
            sort_order, name_generic, uploaded_by)
         VALUES (?,?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?,?,?,?,?, ?,?,?)'
    );
    $stmt->execute([
        images_upload_url() . $file, $file, mb_substr($origName, 0, 255) ?: null, $origRel,
        $variantRows ? json_encode($variantRows, JSON_UNESCAPED_SLASHES) : null, $outMime, $w, $h, $bytes, (int) ($f['size'] ?? 0),
        $m['title'] ?? null, $m['alt_text'] ?? null, $m['caption'] ?? null, $m['description'] ?? null, $m['credit'] ?? null, $m['rights'] ?? null,
        $m['taken_date'] ?? null, $m['category'] ?? null, (int) ($m['in_gallery'] ?? 0), (string) ($m['status'] ?? 'draft'),
        (int) ($m['authentic_confirmed'] ?? 0), (int) ($m['sort_order'] ?? 0), $generic ? 1 : 0, $user,
    ]);
    $id = (int) db()->lastInsertId();
    return images_row($id) ?? ['id' => $id, 'url' => images_upload_url() . $file];
}

function images_row(int $id): ?array
{
    $s = db()->prepare('SELECT * FROM site_images WHERE id = ? LIMIT 1');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/**
 * Index image files that are already on disk (uploaded before the library existed) so they show up
 * in the Image Library with their size and a "needs alt text" flag. Never moves or renames anything.
 *
 * @return int rows added
 */
function images_backfill_uploads(): int
{
    images_ensure_schema();
    $added = 0;
    try {
        $known = db()->query('SELECT url FROM site_images')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $known = array_flip($known);
        $ins = db()->prepare(
            'INSERT IGNORE INTO site_images (url, filename, mime, width, height, bytes, name_generic, status) VALUES (?,?,?,?,?,?,?,?)'
        );
        foreach (['media', 'awards'] as $sub) {
            $dir = __DIR__ . '/uploads/' . $sub;
            if (!is_dir($dir)) continue;
            foreach (scandir($dir) ?: [] as $name) {
                if (!preg_match('/\.(jpe?g|png|webp)$/i', $name)) continue;
                if (preg_match('/-\d+w\.webp$/i', $name)) continue;           // a generated responsive copy
                $url = '/api/uploads/' . $sub . '/' . $name;
                if (isset($known[$url])) continue;
                $path = $dir . '/' . $name;
                $dim = @getimagesize($path);
                if (!$dim) continue;
                $slug = images_slug((string) pathinfo($name, PATHINFO_FILENAME));
                $ins->execute([$url, $name, (string) ($dim['mime'] ?? ''), (int) $dim[0], (int) $dim[1], (int) filesize($path), images_is_generic_name($slug) ? 1 : 0, 'draft']);
                $added += $ins->rowCount();
            }
        }
    } catch (Throwable $e) { if (app_debug()) error_log('images_backfill_uploads: ' . $e->getMessage()); }
    return $added;
}

/* ---------------------------------------------------------------- output */

function images_variants(array $r): array
{
    $v = json_decode((string) ($r['variants'] ?? ''), true);
    return is_array($v) ? $v : [];
}

/** "/a-480w.webp 480w, /a-960w.webp 960w, /a.webp 1600w" - or '' when there is nothing to choose between. */
function images_srcset(array $r): string
{
    $parts = [];
    foreach (images_variants($r) as $v) $parts[] = $v['url'] . ' ' . (int) $v['w'] . 'w';
    if (!$parts || empty($r['width'])) return '';
    $parts[] = $r['url'] . ' ' . (int) $r['width'] . 'w';
    return implode(', ', $parts);
}

/** What a visitor (and a crawler) is allowed to see about a gallery photo. */
function images_public_row(array $r): array
{
    $cats = images_categories();
    return [
        'id' => (int) $r['id'],
        'title' => (string) ($r['title'] ?? ''),
        'alt' => (string) ($r['alt_text'] ?? ''),
        'caption' => (string) ($r['caption'] ?? ''),
        'description' => (string) ($r['description'] ?? ''),
        'credit' => (string) ($r['credit'] ?? ''),
        'date' => $r['taken_date'] ? (string) $r['taken_date'] : null,
        'category' => (string) ($r['category'] ?? ''),
        'category_label' => $cats[$r['category'] ?? ''][0] ?? '',
        'src' => (string) $r['url'],
        'srcset' => images_srcset($r),
        'width' => (int) ($r['width'] ?? 0),
        'height' => (int) ($r['height'] ?? 0),
    ];
}

/** Published gallery photos in display order (also used by spa.php and the image sitemap). */
function images_gallery_rows(): array
{
    images_ensure_schema();
    try {
        return db()->query(
            "SELECT * FROM site_images
             WHERE in_gallery = 1 AND status = 'published' AND category IS NOT NULL AND category <> ''
               AND alt_text IS NOT NULL AND alt_text <> ''
             ORDER BY sort_order ASC, COALESCE(taken_date, DATE(created_at)) DESC, id DESC"
        )->fetchAll() ?: [];
    } catch (Throwable $e) { return []; }
}

function images_gallery_payload(): array
{
    $cats = [];
    foreach (images_categories() as $key => [$label, $desc]) $cats[] = ['key' => $key, 'label' => $label, 'description' => $desc];
    return ['categories' => $cats, 'photos' => array_map('images_public_row', images_gallery_rows())];
}

/** Admin list row: public fields plus everything editable and the health flags. */
function images_admin_row(array $r): array
{
    $alt = trim((string) ($r['alt_text'] ?? ''));
    return [
        'id' => (int) $r['id'], 'url' => (string) $r['url'], 'filename' => (string) $r['filename'],
        'original_name' => $r['original_name'], 'mime' => $r['mime'],
        'width' => (int) ($r['width'] ?? 0), 'height' => (int) ($r['height'] ?? 0),
        'bytes' => (int) ($r['bytes'] ?? 0), 'original_bytes' => (int) ($r['original_bytes'] ?? 0),
        'variant_count' => count(images_variants($r)),
        'title' => (string) ($r['title'] ?? ''), 'alt_text' => $alt, 'caption' => (string) ($r['caption'] ?? ''),
        'description' => (string) ($r['description'] ?? ''), 'credit' => (string) ($r['credit'] ?? ''),
        'rights' => (string) ($r['rights'] ?? ''), 'taken_date' => $r['taken_date'] ? (string) $r['taken_date'] : '',
        'category' => (string) ($r['category'] ?? ''), 'in_gallery' => (int) $r['in_gallery'], 'status' => (string) $r['status'],
        'authentic_confirmed' => (int) $r['authentic_confirmed'], 'sort_order' => (int) $r['sort_order'],
        'name_generic' => (int) $r['name_generic'], 'missing_alt' => $alt === '' ? 1 : 0,
        'created_at' => (string) $r['created_at'],
    ];
}

function images_admin_payload(): array
{
    images_ensure_schema();
    $rows = db()->query('SELECT * FROM site_images ORDER BY in_gallery DESC, sort_order ASC, id DESC')->fetchAll() ?: [];
    $items = array_map('images_admin_row', $rows);
    $sum = [
        'total' => count($items),
        'gallery_published' => 0, 'gallery_draft' => 0, 'missing_alt' => 0, 'generic_names' => 0,
    ];
    foreach ($items as $i) {
        if ($i['in_gallery']) { $i['status'] === 'published' ? $sum['gallery_published']++ : $sum['gallery_draft']++; }
        if ($i['missing_alt']) $sum['missing_alt']++;
        if ($i['name_generic']) $sum['generic_names']++;
    }
    $cats = [];
    foreach (images_categories() as $key => [$label, $desc]) $cats[] = ['key' => $key, 'label' => $label, 'description' => $desc];
    return ['items' => $items, 'summary' => $sum, 'categories' => $cats];
}

/**
 * Validate + normalise the editable metadata from a request body (JSON or multipart).
 * Publishing to /photos needs the things a reader and Google rely on: alt text, caption, category,
 * and the owner's confirmation that it is a real photograph they may publish.
 *
 * @return array columns => values (only the metadata columns)
 */
function images_clean_meta(array $b, array $current = []): array
{
    $pick = static fn(string $k, int $max) => mb_substr(trim((string) ($b[$k] ?? ($current[$k] ?? ''))), 0, $max);
    $cat = trim((string) ($b['category'] ?? ($current['category'] ?? '')));
    if ($cat !== '' && !isset(images_categories()[$cat])) json(['error' => 'Choose one of the six gallery categories.'], 422);
    $date = trim((string) ($b['taken_date'] ?? ($current['taken_date'] ?? '')));
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json(['error' => 'Date must look like 2026-03-04.'], 422);
    $flag = static fn(string $k) => array_key_exists($k, $b)
        ? (in_array($b[$k], [1, '1', true, 'true', 'on'], true) ? 1 : 0)
        : (int) ($current[$k] ?? 0);

    $m = [
        'title' => $pick('title', 200),
        'alt_text' => $pick('alt_text', 300),
        'caption' => $pick('caption', 400),
        'description' => $pick('description', 2000),
        'credit' => $pick('credit', 200),
        'rights' => $pick('rights', 200),
        'taken_date' => $date !== '' ? $date : null,
        'category' => $cat !== '' ? $cat : null,
        'in_gallery' => $flag('in_gallery'),
        'authentic_confirmed' => $flag('authentic_confirmed'),
        'sort_order' => array_key_exists('sort_order', $b) ? (int) $b['sort_order'] : (int) ($current['sort_order'] ?? 0),
    ];
    $status = trim((string) ($b['status'] ?? ($current['status'] ?? 'draft')));
    $m['status'] = $status === 'published' ? 'published' : 'draft';

    if ($m['in_gallery'] && $m['status'] === 'published') {
        $problems = [];
        if (mb_strlen($m['alt_text']) < 8) $problems[] = 'alternative text (describe what the photo shows)';
        if ($m['caption'] === '') $problems[] = 'a visible caption';
        if ($m['category'] === null) $problems[] = 'a category';
        if (!$m['authentic_confirmed']) $problems[] = 'the authenticity / rights confirmation';
        if ($problems) json(['error' => 'To publish on /photos this image still needs: ' . implode(', ', $problems) . '.'], 422);
    }
    return $m;
}

/** Create (upload) a gallery / library image from a multipart admin request. */
function images_admin_create(array $user): array
{
    images_ensure_schema();
    if (empty($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) json(['error' => 'Choose an image file to upload.'], 422);
    $f = $_FILES['file'];
    if ($f['size'] > 12 * 1024 * 1024) json(['error' => 'File must be 12MB or smaller.'], 422);
    $b = $_POST;
    $m = images_clean_meta($b);
    $row = images_store_upload($f, [
        'name' => (string) ($b['file_name'] ?? ''),
        'require_name' => true,
        'meta' => $m,
        'user_id' => (int) $user['id'],
    ]);
    return images_admin_row($row);
}

function images_admin_update(int $id, array $b): array
{
    images_ensure_schema();
    $cur = images_row($id);
    if (!$cur) json(['error' => 'Image not found.'], 404);
    $m = images_clean_meta($b, $cur);
    db()->prepare(
        'UPDATE site_images SET title=?, alt_text=?, caption=?, description=?, credit=?, rights=?, taken_date=?, category=?,
            in_gallery=?, status=?, authentic_confirmed=?, sort_order=? WHERE id=?'
    )->execute([
        $m['title'] ?: null, $m['alt_text'] ?: null, $m['caption'] ?: null, $m['description'] ?: null, $m['credit'] ?: null,
        $m['rights'] ?: null, $m['taken_date'], $m['category'], $m['in_gallery'], $m['status'], $m['authentic_confirmed'],
        $m['sort_order'], $id,
    ]);
    return images_admin_row(images_row($id) ?? $cur);
}

/** Absolute URL for a stored image path, on the production origin when serving the real domain. */
function images_absolute(string $path, string $base): string
{
    return preg_match('#^https?://#i', $path) ? $path : $base . '/' . ltrim($path, '/');
}
