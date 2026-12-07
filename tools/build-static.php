<?php
/**
 * Static build for GitHub Pages.
 *
 * GitHub Pages serves files only, so the PHP page is rendered here, once per language:
 *
 *   php tools/build-static.php en dist/index.html
 *   php tools/build-static.php fa dist/fa.html
 *
 * Both files live at the site root so every relative asset URL (assets/...) keeps working.
 * The build sets DS_STATIC=1, which the boot script and the language switcher read to navigate
 * between index.html and fa.html instead of reloading into a server-rendered cookie.
 *
 * DS_PAGES_HOST / DS_PAGES_PATH describe the public origin, e.g. "user.github.io" and
 * "/dual-sense"; they are only used to write absolute og:url / og:image URLs.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$lang = $argv[1] ?? '';
$target = $argv[2] ?? '';

if (!in_array($lang, ['en', 'fa'], true) || $target === '') {
    fwrite(STDERR, "usage: php tools/build-static.php <en|fa> <output-file>\n");
    exit(1);
}

// A drifted <set>/m/ folder would publish stale phone frames, or none of the light ones at all by
// falling back to the heavy set. Stop here so a local build fails the same way the deploy does.
require __DIR__ . '/check-frames.php';
$frameSets = ds_mobile_frame_sets($root);
if (!ds_mobile_frame_sets_ok($frameSets)) {
    foreach (ds_mobile_frame_reports($frameSets) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    fwrite(STDERR, "mobile frame sets are out of sync with the full-size frames, or older than them\n");
    fwrite(STDERR, "Rebuild them: bash tools/build-frames-mobile.sh\n");
    exit(1);
}

// Persian copy draws from a subset of Vazirmatn; text added after the last rebuild would fall back
// to a system font without anything looking wrong in the build. Name the characters instead.
require __DIR__ . '/check-font.php';
if (!ds_font_ok($root)) {
    foreach (ds_font_report($root) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    fwrite(STDERR, "the Persian font subset no longer covers the page's text\n");
    fwrite(STDERR, "Rebuild it: python tools/build-font-subset.py\n");
    exit(1);
}

// The haptics sequence ships AVIF with a WebP fallback; a missing or drifted AVIF
// set would either 404 at runtime or ship a stale frame next to the current master.
require __DIR__ . '/check-frames-avif.php';
$avifSets = ds_avif_sets($root);
if (!ds_avif_sets_ok($avifSets)) {
    foreach (ds_avif_sets_report($avifSets) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    fwrite(STDERR, "haptics AVIF frames are missing or out of sync with their WebP masters\n");
    fwrite(STDERR, "Rebuild them: regenerate the haptics AVIF set from its WebP masters\n");
    exit(1);
}


$host = getenv('DS_PAGES_HOST') ?: 'localhost';
$path = '/' . trim((string) (getenv('DS_PAGES_PATH') ?: ''), '/');
if ($path === '/') {
    $path = '';
}

// The page reads these instead of a real request, so share URLs come out absolute and correct.
putenv('DS_STATIC=1');
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['HTTPS'] = 'on';
$_SERVER['SCRIPT_NAME'] = $path . '/index.php';
$_SERVER['REQUEST_URI'] = $path . '/';
$_COOKIE['ds_lang'] = $lang;

chdir($root);
ob_start();
require $root . '/index.php';
$html = (string) ob_get_clean();

// Fail the build loudly rather than publishing a half-rendered page.
$checks = [
    'document' => str_contains($html, '<html'),
    'static flag' => str_contains($html, 'data-static="1"'),
    'language' => str_contains($html, 'data-lang="' . $lang . '"'),
    'stylesheet' => str_contains($html, 'assets/css/style.css'),
    'main script' => str_contains($html, 'assets/js/main.js'),
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "build check failed: {$name}\n");
        exit(1);
    }
}

$dir = dirname($target);
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
    fwrite(STDERR, "could not create {$dir}\n");
    exit(1);
}
if (file_put_contents($target, $html) === false) {
    fwrite(STDERR, "could not write {$target}\n");
    exit(1);
}

// Ship the service worker next to the page so its scope covers the whole site.
$sw = $root . '/sw.js';
if (is_file($sw) && !@copy($sw, $dir . '/sw.js')) {
    fwrite(STDERR, "could not copy sw.js\n");
    exit(1);
}

fwrite(STDERR, sprintf("wrote %s (%d bytes, %s)\n", $target, strlen($html), $lang));
