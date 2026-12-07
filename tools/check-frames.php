<?php
// Fails the deploy when a 640x360 mobile frame set has drifted from its full-size master set.
//
// The page only uses <set>/m/ when seq_canvas() finds a frame for every file in <set>; a set that is
// one frame short silently falls back to the heavy set, and a set cut from older footage ships old
// frames without anyone noticing. This turns both into a red build with the fix in the message.
//
// Run from anywhere:  php tools/check-frames.php
$root = dirname(__DIR__);
$sets = [
    'assets/frames' => 'Experience',
    'assets/frames-haptics' => 'Haptics',
    'assets/frames-triggers' => 'Adaptive triggers',
];

$names = static fn (array $files): array => array_map('basename', $files);
$bad = 0;

foreach ($sets as $set => $label) {
    $full = glob($root . '/' . $set . '/f*.webp') ?: [];
    $small = glob($root . '/' . $set . '/m/f*.webp') ?: [];
    $missing = array_diff($names($full), $names($small));
    $extra = array_diff($names($small), $names($full));

    if (!$missing && !$extra && count($full) === count($small)) {
        printf("%-24s %3d frames, mobile set in sync\n", $set . '/', count($full));
        continue;
    }

    $bad++;
    printf(
        "%-24s %3d frames, mobile set %3d frames: %d missing, %d stale\n",
        $set . '/', count($full), count($small), count($missing), count($extra)
    );
    if ($missing) {
        $list = array_slice($missing, 0, 6);
        echo '  missing: ' . implode(', ', $list) . (count($missing) > 6 ? ' …' : '') . "\n";
    }
    if ($extra) {
        $list = array_slice($extra, 0, 6);
        echo '  not in ' . $set . ': ' . implode(', ', $list) . (count($extra) > 6 ? ' …' : '') . "\n";
    }
}

if ($bad) {
    fwrite(STDERR, "\n" . $bad . " mobile frame set(s) out of sync with the full-size frames.\n");
    fwrite(STDERR, "Rebuild them: bash tools/build-frames-mobile.sh\n");
    exit(1);
}

echo "\nAll mobile frame sets match their full-size sets.\n";
