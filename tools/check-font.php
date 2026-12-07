<?php
declare(strict_types=1);

/**
 * The Persian font subset compared with the text the page actually draws.
 *
 * The page loads a ~50 KB subset of Vazirmatn (tools/build-font-subset.py) instead of the 109 KB
 * font. That is only safe while the subset still holds every character the copy uses: a word added
 * after the last rebuild would otherwise be drawn in the system font, which looks broken next to
 * the rest of the line and is easy to miss. This check reads the codepoints the generator baked
 * into the woff2 and compares them with index.php and every include, so a forgotten rebuild stops
 * tools/build-static.php and the deploy workflow instead of reaching the site.
 *
 * It needs no Python and no font library: the generator writes the codepoint list beside the font,
 * together with the sha256 of the woff2 it built. That hash is checked here too, so a font rebuilt
 * or replaced without its manifest (or a manifest edited by hand) fails instead of passing on a list
 * that no longer describes the shipped bytes.
 *
 *   php tools/check-font.php
 */

/** Written by tools/build-font-subset.py beside the subset woff2. */
const DS_FONT_MANIFEST = 'assets/fonts/Vazirmatn-subset.json';
const DS_FONT_SUBSET = 'assets/fonts/Vazirmatn-subset.woff2';

/**
 * The sources whose text the subset has to cover: the page entry and everything it includes,
 * including the language strings under includes/lang/.
 *
 * @return list<string>
 */
function ds_font_sources(string $root): array
{
    $files = [$root . '/index.php'];
    $walk = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/includes', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($walk as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
            $files[] = $file->getPathname();
        }
    }
    sort($files);

    return array_values(array_filter($files, 'is_file'));
}

/**
 * Codepoint => "file:line" for the first place that asks for it.
 *
 * @return array<int, string>
 */
function ds_font_used(string $root): array
{
    $used = [];
    foreach (ds_font_sources($root) as $file) {
        $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
            foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
                $cp = mb_ord($char, 'UTF-8');
                // Indentation and line endings are not glyphs the page draws; a CRLF checkout must not
                // ask the subset for U+000D.
                if ($cp < 0x20 || $cp === 0x7F) {
                    continue;
                }
                if (!isset($used[$cp])) {
                    $used[$cp] = $rel . ':' . ($index + 1);
                }
            }
        }
    }
    ksort($used);

    return $used;
}

/**
 * The manifest the generator wrote beside the subset, or an empty array when it is absent or broken.
 *
 * @return array<string, mixed>
 */
function ds_font_manifest(string $root): array
{
    $path = $root . '/' . DS_FONT_MANIFEST;
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

    return is_array($data) ? $data : [];
}

/**
 * Codepoints baked into the committed subset, as recorded by the generator.
 *
 * @return array<int, true>
 */
function ds_font_subset(string $root): array
{
    $points = [];
    foreach ((array) (ds_font_manifest($root)['codepoints'] ?? []) as $hex) {
        $points[(int) hexdec((string) $hex)] = true;
    }

    return $points;
}

/**
 * Problems that mean the committed woff2 is not the file the codepoint list describes. Decoding a
 * woff2 needs brotli, which PHP does not ship here, so the file is tied to the list by its sha256 and
 * its own header instead: that catches a rebuild whose manifest was not regenerated, a hand-edited
 * list, and a truncated or corrupt file.
 *
 * @return list<string>
 */
function ds_font_file_problems(string $root): array
{
    $path = $root . '/' . DS_FONT_SUBSET;
    if (!is_file($path)) {
        return [];
    }
    $bytes = (string) file_get_contents($path);
    if (strlen($bytes) < 48 || substr($bytes, 0, 4) !== 'wOF2') {
        return [DS_FONT_SUBSET . ' is not a woff2 font'];
    }

    $lines = [];
    $declared = unpack('N', substr($bytes, 8, 4))[1] ?? 0;
    if ($declared !== strlen($bytes)) {
        $lines[] = sprintf('%s declares %d bytes but holds %d', DS_FONT_SUBSET, $declared, strlen($bytes));
    }

    $expected = strtolower((string) (ds_font_manifest($root)['subset_sha256'] ?? ''));
    if ($expected === '') {
        $lines[] = DS_FONT_MANIFEST . ' does not record the subset sha256, so the font file cannot be verified';
    } elseif (!hash_equals($expected, hash('sha256', $bytes))) {
        $lines[] = DS_FONT_SUBSET . ' is not the file its codepoint list was written for';
    }

    // The list itself is hashed too: without that, editing it by hand would keep matching the font.
    $manifest = ds_font_manifest($root);
    $list = implode(',', array_map('strval', (array) ($manifest['codepoints'] ?? [])));
    $listHash = strtolower((string) ($manifest['codepoints_sha256'] ?? ''));
    if ($listHash === '' || !hash_equals($listHash, hash('sha256', $list))) {
        $lines[] = DS_FONT_MANIFEST . ' was edited after it was generated; rebuild the subset';
    }

    return $lines;
}

/**
 * Characters the page's text uses but the subset does not have, with where they are used.
 *
 * @return array<int, string>
 */
function ds_font_gaps(string $root): array
{
    $subset = ds_font_subset($root);
    $gaps = [];
    foreach (ds_font_used($root) as $cp => $where) {
        if (!isset($subset[$cp])) {
            $gaps[$cp] = $where;
        }
    }

    return $gaps;
}

/** True when the shipped subset is the generated one and covers the current text. */
function ds_font_ok(string $root): bool
{
    return is_file($root . '/' . DS_FONT_SUBSET)
        && is_file($root . '/' . DS_FONT_MANIFEST)
        && ds_font_file_problems($root) === []
        && ds_font_gaps($root) === [];
}

/**
 * Human-readable problems, one line each; empty when the subset is in sync.
 *
 * @return list<string>
 */
function ds_font_report(string $root): array
{
    $lines = [];
    foreach ([DS_FONT_SUBSET, DS_FONT_MANIFEST] as $file) {
        if (!is_file($root . '/' . $file)) {
            $lines[] = 'missing ' . $file;
        }
    }
    foreach (ds_font_file_problems($root) as $line) {
        $lines[] = $line;
    }
    foreach (ds_font_gaps($root) as $cp => $where) {
        $char = mb_chr($cp, 'UTF-8');
        $lines[] = sprintf('not in the subset: U+%04X (%s) used in %s', $cp, $char === false ? '?' : $char, $where);
    }

    return $lines;
}

if (PHP_SAPI === 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    $root = dirname(__DIR__);
    if (ds_font_ok($root)) {
        $used = count(ds_font_used($root));
        $size = (int) filesize($root . '/' . DS_FONT_SUBSET);
        printf(
            "font subset ok: covers %d codepoints used by the page (%d KB, woff2 matches its list)\n",
            $used,
            (int) round($size / 1024)
        );
        exit(0);
    }
    foreach (ds_font_report($root) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    fwrite(STDERR, "the Persian font subset no longer matches the page's text\n");
    fwrite(STDERR, "Rebuild it: python tools/build-font-subset.py\n");
    exit(1);
}
