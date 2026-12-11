<?php
/* Regression test for the image library (api/images.php): descriptive file names, generic-name
   detection, automatic optimization + responsive variants, private original, publish rules for
   the /photos gallery, public payload and image-sitemap eligibility.

     php scripts/image_library_test.php

   Runs against the local database and uploads folder and removes everything it creates. */

declare(strict_types=1);

require __DIR__ . '/../api/config.php';
require __DIR__ . '/../api/lib.php';

$fail = 0;
function ok(bool $cond, string $label): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) $fail++;
}

/* json() ends the request with exit(); run the call in a child PHP process to read what it said. */
function child(string $code): string
{
    // A temp script (not `php -r`): quoting of inline code differs between Windows and Linux shells.
    $f = tempnam(sys_get_temp_dir(), 'imglib') . '.php';
    file_put_contents($f, '<?php require ' . var_export(__DIR__ . '/../api/config.php', true) . '; require ' . var_export(__DIR__ . '/../api/lib.php', true) . '; ' . $code);
    $out = (string) shell_exec('"' . PHP_BINARY . '" "' . $f . '" 2>&1');
    @unlink($f);
    return $out;
}

echo "Naming rules\n";
ok(images_slug('Frantz Coutard — MLK Visionary Award (2026)!') === 'frantz-coutard-mlk-visionary-award-2026', 'slug removes punctuation, lowercases, hyphenates');
foreach (['img-7858', 'media-49772c499ba3c6a2', 'logo', 'award-photo', 'cover-final-v2', 'frantz-gallery1', 'photo1', 'untitled', '20261204-153022'] as $bad) {
    ok(images_is_generic_name($bad), "generic: $bad");
}
foreach (['frantz-coutard-executive-portrait', 'frantz-coutard-community-event-2026', 'queens-christmas-toy-giveaway-2026', 'trendcatch-gives-back-logo', 'the-unmonetized-customer-business-framework', 'frantz-coutard-mlk-visionary-award-2026'] as $good) {
    ok(!images_is_generic_name($good), "descriptive: $good");
}

echo "Upload, optimization, originals\n";
images_ensure_schema();
$im = imagecreatetruecolor(3000, 2000);
imagefilledrectangle($im, 0, 0, 3000, 2000, imagecolorallocate($im, 20, 60, 140));
imagefilledellipse($im, 1500, 1000, 900, 900, imagecolorallocate($im, 230, 190, 60));
$tmp = sys_get_temp_dir() . '/imglib_test_' . uniqid() . '.jpg';
imagejpeg($im, $tmp, 92);
$meta = ['title' => 'Test', 'alt_text' => 'A blue test card with a gold circle', 'caption' => 'Test caption', 'category' => 'media-speaking',
         'in_gallery' => 1, 'status' => 'published', 'authentic_confirmed' => 1];
$made = [];
$row = images_store_upload(['name' => 'IMG_7858.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0],
    ['name' => 'image-library-test-fixture-2026', 'require_name' => true, 'meta' => $meta]);
$made[] = $row;
$dir = images_upload_dir();
ok($row['filename'] === 'image-library-test-fixture-2026.webp', 'descriptive name wins over the camera name');
ok(is_file($dir . '/' . $row['filename']), 'optimized file is on disk');
ok((int) $row['width'] === 2000 && (int) $row['height'] === 1333, 'long side capped at 2000px, aspect kept');
ok((int) $row['bytes'] < (int) $row['original_bytes'], 'smaller than the upload (' . $row['bytes'] . ' < ' . $row['original_bytes'] . ' bytes)');
ok(count(images_variants($row)) === 2 && is_file($dir . '/image-library-test-fixture-2026-480w.webp'), '480w and 960w responsive copies written');
ok(str_contains(images_srcset($row), '480w') && str_contains(images_srcset($row), '2000w'), 'srcset lists variants and the main file');
ok($row['original_path'] !== null && is_file(__DIR__ . '/../api/uploads/originals/' . $row['original_path']), 'untouched original preserved');

$row2 = images_store_upload(['name' => 'x.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0],
    ['name' => 'image-library-test-fixture-2026', 'require_name' => true]);
$made[] = $row2;
ok($row2['filename'] === 'image-library-test-fixture-2026-2.webp', 'a taken name gets -2, never overwrites the first');

$row3 = images_store_upload(['name' => 'IMG_0001.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], []);
$made[] = $row3;
ok((int) $row3['name_generic'] === 1 && str_starts_with($row3['filename'], 'frantz-coutard-image-'), 'generic upload still saved, readable name, flagged for review');

$out = child('$t=sys_get_temp_dir()."/imglib_c.jpg"; imagejpeg(imagecreatetruecolor(50,50),$t); images_store_upload(["name"=>"photo1.jpg","tmp_name"=>$t,"size"=>filesize($t),"error"=>0],["require_name"=>true]);');
ok(str_contains($out, 'descriptive file name'), 'gallery upload with a generic name is refused with a clear message');

echo "Publish rules and public payload\n";
$id = (int) $row['id'];
$run = fn(string $json) => child('echo json_encode(images_admin_update(' . $id . ', json_decode(' . var_export($json, true) . ', true))["status"]);');
ok(str_contains($run('{"alt_text":""}'), 'still needs: alternative text'), 'cannot publish without alt text');
ok(str_contains($run('{"authentic_confirmed":0}'), 'authenticity'), 'cannot publish without the authenticity confirmation');
ok(str_contains($run('{"category":"nope"}'), 'six gallery categories'), 'category must be one of the six');
$payload = images_gallery_payload();
$ids = array_column($payload['photos'], 'id');
ok(in_array($id, $ids, true) && count($payload['categories']) === 6, 'published photo is in the public payload; six categories');
ok(!in_array((int) $row2['id'], $ids, true), 'unpublished photo is not public');

echo "Cleanup\n";
foreach ($made as $r) {
    $b = preg_replace('/\.webp$/', '', (string) $r['filename']);
    foreach (['.webp', '-480w.webp', '-960w.webp'] as $s) @unlink($dir . '/' . $b . $s);
    if ($r['original_path']) @unlink(__DIR__ . '/../api/uploads/originals/' . $r['original_path']);
    db()->prepare('DELETE FROM site_images WHERE id = ?')->execute([(int) $r['id']]);
}
@unlink($tmp);
echo $fail === 0 ? "\nAll image library checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
