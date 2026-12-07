<?php
declare(strict_types=1);

/**
 * Mobile frame sets compared with their full-size masters.
 *
 * The page only uses <set>/m/ when seq_canvas() finds a frame for every file in <set>; a set that is
 * one frame short silently falls back to the heavy set, and a set cut from older footage ships old
 * frames without anyone noticing. Both are caught here: the frames are compared by name and by
 * timestamp, so a mobile frame older than the master it was made from marks the set as stale.
 * tools/build-static.php and the deploy workflow both run this, so a drifted set fails the build
 * instead of reaching the site.
 *
 * The timestamp check allows a little slack: a fresh git checkout writes both sets at once, so their
 * order down to the second says nothing about content. Real staleness is minutes or days apart.
 *
 *   php tools/check-frames.php
 */

/** Seconds a mobile frame may be older than its master before it counts as stale. */
const DS_FRAME_STALE_TOLERANCE = 60;

/**
 * One row per set: path, frame counts, the file names that only exist on one side, and the mobile
 * frames that are older than the master they were cut from.
 *
 * @return list<array{set: string, label: string, full: int, small: int, missing: list<string>, extra: list<string>, stale: list<string>}>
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

        // A master re-cut after the mobile copy was generated leaves the phone on the old frames
        // while the desktop shows the new ones, which is invisible in the counts.
        $stale = [];
        foreach (array_intersect($full, $small) as $name) {
            $masterTime = (int) filemtime($root . '/' . $set . '/' . $name);
            $smallTime = (int) filemtime($root . '/' . $set . '/m/' . $name);
            if ($masterTime - $smallTime > DS_FRAME_STALE_TOLERANCE) {
                $stale[] = $name;
            }
        }

        $rows[] = [
            'set' => $set,
            'label' => $label,
            'full' => count($full),
            'small' => count($small),
            'missing' => array_values(array_diff($full, $small)),
            'extra' => array_values(array_diff($small, $full)),
            'stale' => $stale,
        ];
    }
    return $rows;
}

/** True when every <set>/m/ matches its full-size set by name and is not older than it. */
function ds_mobile_frame_sets_ok(array $rows): bool
{
    foreach ($rows as $row) {
        if ($row['missing'] || $row['extra'] || $row['stale'] || $row['full'] !== $row['small']) {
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
        if (!$row['missing'] && !$row['extra'] && !$row['stale'] && $row['full'] === $row['small']) {
            continue;
        }
        $lines[] = sprintf(
            '%-24s %3d frames, mobile set %3d frames: %d missing, %d leftover, %d older than the master',
            $row['set'] . '/',
            $row['full'],
            $row['small'],
            count($row['missing']),
            count($row['extra']),
            count($row['stale'])
        );
        $details = [
            'missing' => 'missing: ',
            'extra' => 'not in ' . $row['set'] . ': ',
            'stale' => 'cut from an older master: ',
        ];
        foreach ($details as $key => $prefix) {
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
    fwrite(STDERR, "\n" . $bad . " mobile frame set(s) out of sync or stale.\n");
    fwrite(STDERR, "Rebuild them: bash tools/build-frames-mobile.sh\n");
    exit(1);
}
