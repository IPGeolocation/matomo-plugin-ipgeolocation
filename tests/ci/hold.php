<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/*
 * Second process for tests/ci/file-checks.php. Plays a tracking request that has a database open,
 * or another update run that holds the update lock, until it reads a line on its input.
 *
 * Usage: php hold.php reader <file.mmdb> <ip>
 *        php hold.php lock <lock file>
 * Prints "ready ..." once it holds the file, then "done ..." after the line on its input.
 */

require __DIR__ . '/bootstrap.php';

use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;

$mode = isset($argv[1]) ? $argv[1] : '';

if ($mode === 'reader') {
    $reader = DatabaseSet::openReader($argv[2]);
    $before = $reader->get($argv[3]);
    echo 'ready ' . json_encode($before['threat_score'] ?? null) . "\n";
    fgets(STDIN);
    // the process still reads through the handle it opened before the file was replaced
    $after = $reader->get($argv[3]);
    $reader->close();
    echo 'done ' . json_encode($after['threat_score'] ?? null) . "\n";
    exit(0);
}

if ($mode === 'lock') {
    $handle = fopen($argv[2], 'c');
    $locked = $handle !== false && flock($handle, LOCK_EX);
    echo 'ready ' . ($locked ? 'locked' : 'not-locked') . "\n";
    fgets(STDIN);
    flock($handle, LOCK_UN);
    fclose($handle);
    echo "done\n";
    exit(0);
}

fwrite(STDERR, "unknown mode\n");
exit(2);
