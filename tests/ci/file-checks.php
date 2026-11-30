<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/*
 * File handling checks, run in CI on Linux and Windows: php tests/ci/file-checks.php
 *
 * Covers what can differ between operating systems:
 *   A. reading a database folder whose path has spaces, native and forward separators
 *   B. installing a release, and replacing it while another process, or this process, has it open
 *   C. the update lock between two processes
 *   D. a folder the plugin cannot write to (chmod on Linux, a deny rule on Windows)
 *   E. uninstall cleanup while a tracking request has a downloaded file open
 *   F. links (symlinks, Windows junctions) in the folder: never followed
 *
 * Uses the invented test databases in tests/ci/fixtures and a stand-in for the download server.
 */

namespace Piwik\Plugins\IPGeolocation\tests\ci;

require __DIR__ . '/bootstrap.php';

use Piwik\Option;
use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;
use Piwik\Plugins\IPGeolocation\Database\RecordMapper;
use Piwik\Plugins\IPGeolocation\TrafficQuality;
use Piwik\Plugins\IPGeolocation\Updater\Cleanup;
use Piwik\Plugins\IPGeolocation\Updater\DatabaseUpdater;
use Piwik\Plugins\IPGeolocation\Updater\DownloadLink;
use Piwik\Plugins\IPGeolocation\Updater\HttpTransport;
use Piwik\Plugins\IPGeolocation\Updater\StateStore;
use Piwik\Plugins\IPGeolocation\Updater\UpdateException;
use ZipArchive;

const PRODUCT = 'security-pro/ip-security-v4';
const TOR_IP = '198.51.100.7';

$windows = DIRECTORY_SEPARATOR === '\\';
// PHP 7.3 and newer open files with delete sharing on Windows, so an open file can be renamed or removed
$deleteSharing = !$windows || PHP_VERSION_ID >= 70300;
$fixtures = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures';
$passed = 0;
$failed = 0;

function check($name, $ok, $detail = '')
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($detail !== '' ? ' | ' . $detail : '') . "\n";
}

function path(...$parts)
{
    return implode(DIRECTORY_SEPARATOR, $parts);
}

/** Removes a tree; links are removed themselves, never followed. */
function removeAll($path)
{
    if (is_link($path) || isJunction($path)) {
        @unlink($path) || @rmdir($path);
        return;
    }

    if (is_dir($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                removeAll($path . DIRECTORY_SEPARATOR . $entry);
            }
        }

        @rmdir($path);
    } elseif (file_exists($path)) {
        @unlink($path);
    }
}

/** On Windows, lstat() and readlink() also see junctions. */
function isJunction($path)
{
    return DIRECTORY_SEPARATOR === '\\' && is_dir($path) && @readlink($path) !== false;
}

/** Starts tests/ci/hold.php in a second PHP process and waits until it holds the file. */
function startHolder(array $args)
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . DIRECTORY_SEPARATOR . 'hold.php');

    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }

    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    $ready = trim((string) fgets($pipes[1]));

    return ['process' => $process, 'pipes' => $pipes, 'ready' => $ready];
}

/** Lets the holder continue and returns its last line and exit code. */
function stopHolder(array $holder)
{
    fwrite($holder['pipes'][0], "go\n");
    fflush($holder['pipes'][0]);
    $done = trim((string) fgets($holder['pipes'][1]));
    $errors = trim((string) stream_get_contents($holder['pipes'][2]));

    foreach ($holder['pipes'] as $pipe) {
        fclose($pipe);
    }

    $code = proc_close($holder['process']);

    return ['done' => $done, 'code' => $code, 'errors' => $errors];
}

/** Stand-in for the download server: a status answer and local ZIP files. */
class FakeTransport extends HttpTransport
{
    public $release = '2026-11-30 00:00:00';
    public $zip = '';

    public function get($url, $timeout)
    {
        $entry = ['lastWeeklyUpdate' => $this->release, 'lastDailyUpdate' => $this->release];

        return ['status' => 200, 'data' => json_encode(['securityDatabasesLastModified' => ['ipSecurityDatabase' => $entry]])];
    }

    public function download($url, $destination, $timeout)
    {
        copy($this->zip, $destination);
    }
}

function makeZip($zipPath, $databaseFile)
{
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFile($databaseFile, 'db-ip-security.mmdb');
    $zip->addFromString('checksum.txt', hash_file('sha256', $databaseFile) . "  db-ip-security.mmdb\n");
    $zip->addFromString('README.md', "test release\n");
    $zip->close();
}

function updateResult(DatabaseUpdater $updater)
{
    try {
        $results = $updater->run();
        $state = $results[PRODUCT];
        $error = isset($state['error']) ? ' ' . json_encode($state['error']) : '';

        return $state['result'] . $error;
    } catch (UpdateException $e) {
        return 'exception ' . $e->getReason();
    }
}

function stagingFiles($folder)
{
    return array_values(array_filter(scandir($folder) ?: [], function ($entry) {
        return strpos($entry, DatabaseUpdater::STAGING_PREFIX) === 0;
    }));
}

function lookupScore($folder)
{
    $set = new DatabaseSet($folder);
    $result = TrafficQuality::forIp(TOR_IP, $set);
    $set->close();
    TrafficQuality::reset();

    return $result === null ? null : $result['threat_score'];
}

$base = path(sys_get_temp_dir(), 'ipgeolocation checks ' . getmypid());
removeAll($base);
mkdir($base, 0755, true);

$version = class_exists('Composer\InstalledVersions') ? \Composer\InstalledVersions::getPrettyVersion('maxmind-db/reader') : '?';
echo 'PHP ' . PHP_VERSION . ' on ' . PHP_OS . ', MaxMind reader ' . $version . ', work folder: ' . $base . "\n";

// ---------- A. reading a folder ----------
$folder = path($base, 'database folder');
mkdir($folder);
copy(path($fixtures, 'location.mmdb'), path($folder, 'location.mmdb'));
copy(path($fixtures, 'hosting.mmdb'), path($folder, 'hosting.mmdb'));
copy(path($fixtures, 'other-vendor.mmdb'), path($folder, 'GeoLite2-City.mmdb'));
copy(path($fixtures, 'location.mmdb'), path($folder, '.download-in-progress.mmdb'));

foreach ($windows ? [$folder, str_replace('\\', '/', $folder)] : [$folder] as $variant) {
    $set = new DatabaseSet($variant);
    $readers = $set->getReaders();
    $location = RecordMapper::toLocation($set->lookup('192.0.2.10', DatabaseSet::KIND_LOCATION));
    $ipv6 = RecordMapper::toLocation($set->lookup('2001:db8::1', DatabaseSet::KIND_LOCATION));
    $label = $variant === $folder ? 'native path' : 'forward slashes';
    check(
        "A1 folder with a space ($label): 2 databases opened, other vendor skipped, hidden file skipped",
        count($readers) === 2 && count($set->getIgnoredFiles()) === 1 && empty($set->getProblems()),
        count($readers) . ' opened, ' . count($set->getIgnoredFiles()) . ' skipped, problems ' . json_encode($set->getProblems())
    );
    check(
        "A2 location lookups ($label)",
        ($location['city_name'] ?? '') === 'Amsterdam' && ($ipv6['country_code'] ?? '') === 'DE',
        ($location['city_name'] ?? '-') . ' / ' . ($ipv6['country_code'] ?? '-')
    );
    $set->close();
}

// ---------- B. installing and replacing ----------
$db = path($base, 'downloads here', 'db');
$zips = path($base, 'zips');
mkdir($zips);
makeZip(path($zips, 'release1.zip'), path($fixtures, 'security.mmdb'));
makeZip(path($zips, 'release2.zip'), path($fixtures, 'security-new.mmdb'));

$link = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/' . PRODUCT . '?apiKey=TESTKEY');
$transport = new FakeTransport();
$transport->zip = path($zips, 'release1.zip');
$now = 1796000000;
$clock = function () use (&$now) {
    return $now;
};
$updater = new DatabaseUpdater($db, [$link], 'weekly', $transport, null, $clock);
$installed = path($db, 'security-pro-ip-security-v4--db-ip-security.mmdb');

$result = updateResult($updater);
check(
    'B1 first install into a new folder',
    $result === 'updated' && is_file($installed) && lookupScore($db) === 45,
    $result . ', score ' . json_encode(lookupScore($db))
);
check('B1 no unfinished download files left', stagingFiles($db) === [], json_encode(stagingFiles($db)));

// another process (a tracking request) has the installed file open while a new release is installed
$holder = startHolder(['reader', $installed, TOR_IP]);
$transport->release = '2026-12-07 00:00:00';
$transport->zip = path($zips, 'release2.zip');
$now += 7 * 86400;
$result = updateResult($updater);
$score = lookupScore($db);
$stopped = stopHolder($holder);
if ($deleteSharing) {
    check('B2 install while another process has the file open', $result === 'updated' && $score === 60, $result . ', new score ' . json_encode($score));
} else {
    // PHP 7.2 on Windows: an open file can be neither replaced nor renamed
    check(
        'B2 (PHP 7.2 on Windows) install while another process has the file open: clear error, old file kept',
        strpos($result, 'failed {"reason":"' . UpdateException::CANNOT_INSTALL . '"') === 0 && $score === 45,
        $result . ', score ' . json_encode($score)
    );
}
check(
    'B2 the other process keeps reading without errors',
    $holder['ready'] === 'ready 45' && strpos($stopped['done'], 'done ') === 0 && $stopped['code'] === 0,
    $holder['ready'] . ' / ' . $stopped['done'] . ' / exit ' . $stopped['code'] . ($stopped['errors'] !== '' ? ' / ' . substr($stopped['errors'], 0, 200) : '')
);
check('B2 no unfinished download files left', stagingFiles($db) === [], json_encode(stagingFiles($db)));

if ($result !== 'updated') {
    $now += 86400;
    $retry = updateResult($updater);
    check('B3 the next run installs it once the file is closed', $retry === 'updated' && lookupScore($db) === 60, $retry);
}

// this process itself has the file open (shared set, as during a scheduled task run) while a release is installed
$shared = DatabaseSet::forFolder($db);
$before = TrafficQuality::forIp(TOR_IP, $shared);
TrafficQuality::reset();
$transport->release = '2026-12-14 00:00:00';
$transport->zip = path($zips, 'release1.zip');
$now += 7 * 86400;
$result = updateResult($updater);
check(
    'B4 install while this process has the file open',
    $before['threat_score'] === 60 && $result === 'updated' && lookupScore($db) === 45,
    'before ' . json_encode($before['threat_score']) . ', ' . $result . ', after ' . json_encode(lookupScore($db))
);
DatabaseSet::resetShared();

// ---------- C. update lock ----------
$holder = startHolder(['lock', path($db, DatabaseUpdater::LOCK_FILE)]);
$busy = updateResult($updater);
stopHolder($holder);
check('C1 a second run while another one holds the lock is refused', $holder['ready'] === 'ready locked' && $busy === 'exception ' . UpdateException::BUSY, $holder['ready'] . ' / ' . $busy);
$now += 86400;
$afterLock = updateResult($updater);
check('C2 the next run works once the lock is free', in_array($afterLock, ['up_to_date', 'no_change', 'updated'], true), $afterLock);

// ---------- D. folder the plugin cannot write to ----------
$readOnly = path($base, 'read only');
mkdir($readOnly);
$restore = null;

if ($windows) {
    $user = getenv('USERNAME');
    exec('icacls ' . escapeshellarg($readOnly) . ' /deny ' . escapeshellarg($user . ':(OI)(CI)(W)') . ' 2>&1', $out, $code);
    $restore = function () use ($readOnly, $user) {
        exec('icacls ' . escapeshellarg($readOnly) . ' /remove:d ' . escapeshellarg($user) . ' 2>&1');
    };
    $how = 'icacls deny write, exit ' . $code;
} elseif (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $how = null;
} else {
    chmod($readOnly, 0555);
    $restore = function () use ($readOnly) {
        chmod($readOnly, 0755);
    };
    $how = 'chmod 0555';
}

if ($how === null) {
    echo "skip D1 (running as root, which can write anywhere)\n";
} else {
    $readOnlyUpdater = new DatabaseUpdater($readOnly, [$link], 'weekly', $transport, new StateStore(), $clock);
    $result = updateResult($readOnlyUpdater);
    check(
        'D1 folder that cannot be written: clear error, nothing written',
        $result === 'exception ' . UpdateException::FOLDER_NOT_WRITABLE && count(scandir($readOnly)) === 2,
        $how . ', ' . $result
    );
    $restore();
}

// ---------- E. uninstall cleanup while a tracking request has a downloaded file open ----------
copy(path($fixtures, 'location.mmdb'), path($db, 'my-own-copy.mmdb'));
$holder = startHolder(['reader', $installed, TOR_IP]);

try {
    (new Cleanup())->run();
    $cleanupError = '';
} catch (\Throwable $e) {
    $cleanupError = get_class($e) . ': ' . $e->getMessage();
}

$stillThere = is_file($installed);
stopHolder($holder);
check('E1 uninstall cleanup runs without errors', $cleanupError === '', $cleanupError);
check('E1 records removed, file copied in by hand kept', Option::getLike('IPGeolocation\_download\_%') === [] && is_file(path($db, 'my-own-copy.mmdb')));
if ($deleteSharing) {
    check('E1 downloaded file removed although it was open', !$stillThere, $stillThere ? 'still there' : 'removed');
} else {
    echo 'note E1 (PHP 7.2 on Windows): a file that is open cannot be removed, ' . ($stillThere ? 'still there as expected' : 'removed') . "\n";
}

// ---------- F. links in the database folder are never followed ----------
$outside = path($base, 'outside');
mkdir($outside);
file_put_contents(path($outside, 'precious.txt'), 'keep me');

$linkKinds = ['symlink' => function ($target, $name) {
    return @symlink($target, $name);
}];

if ($windows) {
    $linkKinds['junction'] = function ($target, $name) {
        exec('mklink /J ' . escapeshellarg($name) . ' ' . escapeshellarg($target) . ' 2>&1', $out, $code);
        return $code === 0;
    };
}

foreach ($linkKinds as $kind => $makeLink) {
    // folder links with the names the plugin removes: the staging folder of development versions,
    // an unfinished download, and an installed database
    $linkFolder = path($base, "link checks $kind");
    mkdir($linkFolder);
    $names = ['.downloads', DatabaseUpdater::STAGING_PREFIX . 'security-pro-ip-security-v4.zip', 'security-pro-ip-security-v4--db-ip-security.mmdb'];
    $made = 0;

    foreach ($names as $name) {
        $made += $makeLink($outside, path($linkFolder, $name)) ? 1 : 0;
    }

    if ($made !== count($names)) {
        echo "skip F1 $kind (cannot create one here)\n";
        continue;
    }

    (new StateStore())->set(PRODUCT, ['product' => PRODUCT, 'folder' => $linkFolder, 'result' => 'updated', 'files' => ['db-ip-security.mmdb' => '']]);
    (new Cleanup())->run();
    $updaterInLinks = new DatabaseUpdater($linkFolder, [$link], 'weekly', $transport, null, $clock);
    $now += 86400;
    $linkResult = updateResult($updaterInLinks);
    $kept = is_file(path($outside, 'precious.txt')) && scandir($outside) === ['.', '..', 'precious.txt'];
    check("F1 uninstall and update with {$kind}s named like plugin files: target folder untouched", $kept, ($kept ? 'kept' : 'CHANGED: ' . json_encode(scandir($outside))) . ', update ' . $linkResult);
}

// an unfinished download name that is a link to a file outside
$fileLink = path($db, DatabaseUpdater::STAGING_PREFIX . 'security-pro-ip-security-v4.zip');

if (@symlink(path($outside, 'precious.txt'), $fileLink)) {
    $transport->release = '2026-12-21 00:00:00';
    $now += 7 * 86400;
    $result = updateResult($updater);
    check('F2 download over a staging name that is a link: target untouched', file_get_contents(path($outside, 'precious.txt')) === 'keep me' && $result === 'updated', $result);
} else {
    echo "skip F2 (cannot create a file link here)\n";
}

removeAll($base);
echo "passed $passed, failed $failed\n";
exit($failed === 0 ? 0 : 1);
