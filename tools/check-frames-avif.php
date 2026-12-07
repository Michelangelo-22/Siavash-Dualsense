<?php
/**
 * Haptics AVIF frame set check.
 *
 * The page serves AVIF for the haptics sequence when the browser supports it,
 * falling back to WebP. A missing or stale AVIF frame would either 404 at runtime
 * (after the probe flips the extension) or ship an outdated frame next to the
 * current WebP master, so the build stops here and names the frames that are out
 * of sync.
 *
 *   php tools/check-frames-avif.php
 */
declare(strict_types=1);

const DS_AVIF_STALE_TOLERANCE = 60;

function ds_avif_sets(string $root): array
{
    $locations = [
        'assets/frames-haptics' => 'Haptics (full)',
        'assets/frames-haptics/m' => 'Haptics (mobile)',
    ];
    $rows = [];
    foreach ($locations as $dir => $label) {
        $webp = array_map('basename', glob($root . '/' . $dir . '/f*.webp') ?: []);
        $avif = array_map('basename', glob($root . '/' . $dir . '/f*.avif') ?: []);
        sort($webp);
        sort($avif);

        // WebP masters are the source of truth; AVIF copies must cover exactly them.
        $webpBase = array_map(static fn($n) => pathinfo($n, PATHINFO_FILENAME), $webp);
        $avifBase = array_map(static fn($n) => pathinfo($n, PATHINFO_FILENAME), $avif);

        $stale = [];
        foreach (array_intersect($webpBase, $avifBase) as $name) {
            $masterTime = (int) filemtime($root . '/' . $dir . '/' . $name . '.webp');
            $avifTime = (int) filemtime($root . '/' . $dir . '/' . $name . '.avif');
            if ($masterTime - $avifTime > DS_AVIF_STALE_TOLERANCE) {
                $stale[] = $name . '.avif';
            }
        }

        $rows[] = [
            'dir' => $dir,
            'label' => $label,
            'webp' => count($webp),
            'avif' => count($avif),
            'missing' => array_values(array_diff($webpBase, $avifBase)),
            'extra' => array_values(array_diff($avifBase, $webpBase)),
            'stale' => $stale,
        ];
    }
    return $rows;
}

function ds_avif_sets_ok(array $rows): bool
{
    foreach ($rows as $row) {
        if ($row['missing'] || $row['extra'] || $row['stale'] || $row['webp'] !== $row['avif'] || $row['webp'] === 0) {
            return false;
        }
    }
    return true;
}

function ds_avif_sets_report(array $rows): array
{
    $lines = [];
    foreach ($rows as $row) {
        if (!$row['missing'] && !$row['extra'] && !$row['stale'] && $row['webp'] === $row['avif'] && $row['webp'] > 0) {
            continue;
        }
        $lines[] = sprintf(
            '%-28s %3d webp, %3d avif: %d missing, %d leftover, %d older than the master',
            $row['dir'] . '/',
            $row['webp'],
            $row['avif'],
            count($row['missing']),
            count($row['extra']),
            count($row['stale'])
        );
        $details = [
            'missing' => 'missing avif: ',
            'extra' => 'avif without webp master: ',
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

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $rows = ds_avif_sets(dirname(__DIR__));

    if (ds_avif_sets_ok($rows)) {
        foreach ($rows as $row) {
            printf("%-28s %3d avif frames in sync\n", $row['dir'] . '/', $row['avif']);
        }
        echo "\nAll haptics AVIF frames match their WebP masters.\n";
        exit(0);
    }

    foreach (ds_avif_sets_report($rows) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    fwrite(STDERR, "\nRebuild them: regenerate the haptics AVIF set from its WebP masters.\n");
    exit(1);
}
