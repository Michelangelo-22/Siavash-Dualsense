<?php
declare(strict_types=1);

/**
 * Mobile frame sets compared with their full-size masters.
 *
 * The page only uses <set>/m/ when seq_canvas() finds a frame for every file in <set>; a set that is
 * one frame short silently falls back to the heavy set, and a set cut from older footage ships old
 * frames without anyone noticing. tools/build-static.php and the deploy workflow both run this, so a
 * drifted set fails the build instead of reaching the site.
 *
 *   php tools/check-frames.php
 */

/**
 * One row per set: path, frame counts, and the file names that only exist on one side.
 *
 * @return list<array{set: string, label: string, full: int, small: int, missing: list<string>, extra: list<string>}>
 */
function ds_mobile_frame_sets(string $root): array
{
    $sets = [
        'assets/frames' => 'Experience',
        'assets/frames-haptics' => 'Haptics',
        'assets/frames-triggers' => 'Adaptive triggers',
    ];
    $rows = [];
    foreach ($sets as $set => $label) {
        $full = array_map('basename', glob($root . '/' . $set . '/f*.webp') ?: []);
        $small = array_map('basename', glob($root . '/' . $set . '/m/f*.webp') ?: []);
        sort($full);
        sort($small);
        $rows[] = [
            'set' => $set,
            'label' => $label,
            'full' => count($full),
            'small' => count($small),
            'missing' => array_values(array_diff($full, $small)),
            'extra' => array_values(array_diff($small, $full)),
        ];
    }
    return $rows;
}

/** True when every <set>/m/ holds exactly the frames of its full-size set. */
function ds_mobile_frame_sets_ok(array $rows): bool
{
    foreach ($rows as $row) {
        if ($row['missing'] || $row['extra'] || $row['full'] !== $row['small']) {
            return false;
        }
    }
    return true;
}

/**
 * Build-log lines naming what is out of sync, one per set, with up to six example file names.
 *
 * @return list<string>
 */
function ds_mobile_frame_reports(array $rows): array
{
    $lines = [];
    foreach ($rows as $row) {
        if (!$row['missing'] && !$row['extra'] && $row['full'] === $row['small']) {
            continue;
        }
        $lines[] = sprintf(
            '%-24s %3d frames, mobile set %3d frames: %d missing, %d stale',
            $row['set'] . '/',
            $row['full'],
            $row['small'],
            count($row['missing']),
            count($row['extra'])
        );
        foreach (['missing' => 'missing: ', 'extra' => 'not in ' . $row['set'] . ': '] as $key => $prefix) {
            if (!$row[$key]) {
                continue;
            }
            $list = array_slice($row[$key], 0, 6);
            $lines[] = '  ' . $prefix . implode(', ', $list) . (count($row[$key]) > 6 ? ' …' : '');
        }
    }
    return $lines;
}

// Included from tools/build-static.php the helper functions are all that is wanted; only a direct
// command line run prints a table and sets the exit status.
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $rows = ds_mobile_frame_sets(dirname(__DIR__));

    if (ds_mobile_frame_sets_ok($rows)) {
        foreach ($rows as $row) {
            printf("%-24s %3d frames, mobile set in sync\n", $row['set'] . '/', $row['full']);
        }
        echo "\nAll mobile frame sets match their full-size sets.\n";
        exit(0);
    }

    foreach (ds_mobile_frame_reports($rows) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    $bad = 0;
    foreach ($rows as $row) {
        $bad += ds_mobile_frame_sets_ok([$row]) ? 0 : 1;
    }
    fwrite(STDERR, "\n" . $bad . " mobile frame set(s) out of sync with the full-size frames.\n");
    fwrite(STDERR, "Rebuild them: bash tools/build-frames-mobile.sh\n");
    exit(1);
}
