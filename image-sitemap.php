<?php
/* ============================================================
   FrantzCoutard.com — dynamic IMAGE sitemap
   Served at https://frantzcoutard.com/image-sitemap.xml (rewrite in the root .htaccess) and
   listed in robots.txt. Built fresh on every request from what is actually published, so it
   never needs hand editing:

     /photos          every published photo in the Official Photography & Media Gallery
     /blog/{id}       the cover image of each published article
     /events          event banners and gallery pictures
     /awards          award images
     any page         the images the site's own pages use (api/image_pages.json, written by
                      `npm run images:audit` from the built pages)

   Only published, indexable pages appear (the same pages sitemap.php lists), only images that
   really exist on this server (so every <image:loc> answers HTTP 200), each under the page
   that shows it. Defensive like sitemap.php: if the database is unreachable the static part
   is still emitted, never a 500.

   Submit it in Search Console only with the owner's approval.
   ============================================================ */

declare(strict_types=1);

require __DIR__ . '/api/config.php';

$base = rtrim((string) env('APP_URL', 'https://frantzcoutard.com'), '/');
if (preg_match('/^(www\.)?frantzcoutard\.com$/i', (string) ($_SERVER['HTTP_HOST'] ?? ''))) {
    $base = 'https://frantzcoutard.com';
}

/** Map a stored image reference to an absolute URL, or null when it is not a real local file. */
function imgsm_resolve(string $ref, string $base): ?string
{
    $ref = trim($ref);
    if ($ref === '') return null;
    // Our own absolute URLs count as local; other hosts are not ours to vouch for.
    if (preg_match('#^https?://#i', $ref)) {
        $host = (string) parse_url($ref, PHP_URL_HOST);
        if (!preg_match('/^(www\.)?frantzcoutard\.com$/i', $host)) return null;
        $ref = (string) parse_url($ref, PHP_URL_PATH);
    }
    $ref = '/' . ltrim($ref, '/');
    if (!preg_match('#\.(jpe?g|png|webp|gif|svg)$#i', $ref)) return null;
    if (stripos($ref, 'favicon') !== false || stripos($ref, 'apple-touch-icon') !== false) return null;   // not page content
    $root = __DIR__;
    $candidates = [];
    if (strpos($ref, '/api/uploads/') === 0) {
        if (strpos($ref, '/api/uploads/new_school/') === 0 || strpos($ref, '/api/uploads/receipts/') === 0) return null;   // private
        $candidates[] = $root . $ref;
    } else {
        $candidates[] = $root . '/frontend/dist' . $ref;
        $candidates[] = $root . '/frontend/public' . $ref;
    }
    foreach ($candidates as $p) {
        if (is_file($p)) return $base . implode('/', array_map('rawurlencode', explode('/', $ref)));
    }
    return null;
}

/** [pageUrl => [imageUrl => true]] */
$pages = [];
$add = static function (string $path, string $ref) use (&$pages, $base): void {
    $abs = imgsm_resolve($ref, $base);
    if ($abs === null) return;
    $loc = $path === '' ? $base . '/' : $base . $path;
    $pages[$loc][$abs] = true;
};

// 1. Pages' own images (build-time audit). Skipped quietly when the file is not there yet.
$manifest = @json_decode((string) @file_get_contents(__DIR__ . '/api/image_pages.json'), true);
if (is_array($manifest) && isset($manifest['pages']) && is_array($manifest['pages'])) {
    foreach ($manifest['pages'] as $path => $imgs) {
        if (!is_string($path) || !is_array($imgs)) continue;
        foreach ($imgs as $img) { if (is_string($img)) $add($path === '/' ? '' : $path, $img); }
    }
}

// 2. Database-driven content.
try {
    require_once __DIR__ . '/api/images.php';   // needs only config.php's db(); not the whole of lib.php

    // The Official Photography & Media Gallery.
    $photoRows = images_gallery_rows();
    foreach ($photoRows as $r) {
        $add('/photos', (string) $r['url']);
    }

    // Published articles: the cover image sits under its own article URL.
    $siteToday = (new DateTimeImmutable('now', new DateTimeZone((string) env('APP_TIMEZONE', 'America/New_York'))))->format('Y-m-d');
    try {
        $s = db()->prepare("SELECT id, cover_image FROM posts WHERE status = 'published' AND (published_at IS NULL OR published_at <= ?) AND cover_image IS NOT NULL AND cover_image <> ''");
        $s->execute([$siteToday]);
        foreach ($s->fetchAll() as $p) $add('/blog/' . (int) $p['id'], (string) $p['cover_image']);
    } catch (Throwable $e) { /* old database without posts.status: skip, articles are optional here */ }

    // Events page: banner + gallery pictures of every event.
    try {
        foreach (db()->query("SELECT image_url, gallery_images FROM events") as $e) {
            if (!empty($e['image_url'])) $add('/events', (string) $e['image_url']);
            $g = json_decode((string) ($e['gallery_images'] ?? ''), true);
            if (is_array($g)) foreach ($g as $u) if (is_string($u)) $add('/events', $u);
        }
    } catch (Throwable $e) { /* optional */ }

    // Awards page.
    try {
        foreach (db()->query("SELECT image FROM awards WHERE image IS NOT NULL AND image <> ''") as $a) $add('/awards', (string) $a['image']);
    } catch (Throwable $e) { /* optional */ }
} catch (Throwable $e) {
    /* Database unreachable: the static part above is still a valid sitemap. */
}

// /photos only exists as an indexable page once it has something to show (sitemap.php does the same).
if (empty($photoRows ?? [])) unset($pages[$base . '/photos']);

header_remove('Content-Type');
header('Content-Type: application/xml; charset=utf-8');
header('X-Robots-Tag: noindex');        // the sitemap file itself is not a search result
header('Cache-Control: public, max-age=3600');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
ksort($pages);
foreach ($pages as $loc => $imgs) {
    $list = array_slice(array_keys($imgs), 0, 1000);      // Google's limit per page entry
    echo "  <url>\n    <loc>" . htmlspecialchars($loc, ENT_XML1) . "</loc>\n";
    foreach ($list as $img) {
        echo "    <image:image>\n      <image:loc>" . htmlspecialchars($img, ENT_XML1) . "</image:loc>\n    </image:image>\n";
    }
    echo "  </url>\n";
}
echo "</urlset>\n";
