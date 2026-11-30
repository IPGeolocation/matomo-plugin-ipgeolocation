<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Updater;

use MaxMind\Db\Reader;
use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;
use Piwik\Plugins\IPGeolocation\TrafficQuality;

/**
 * Keeps the downloaded databases up to date.
 *
 * One run:
 * 1. one request to the public status endpoint (no key) for the release time
 *    of every product;
 * 2. per download link: skip when the release time is the one already
 *    installed; otherwise download the ZIP into a hidden staging folder, check
 *    every .mmdb file against checksum.txt, open it, and move it into the
 *    product's subfolder (a rename, so tracking never reads a half-copied file);
 * 3. any failure keeps the installed files and is retried on the next run.
 *
 * Products the status endpoint does not list are downloaded once per update
 * cycle and installed only when the files changed.
 */
class DatabaseUpdater
{
    public const STATUS_URL = 'https://database.ipgeolocation.io/v2/status';
    /**
     * Downloads in progress, and replaced files that were still open, are hidden files named
     * .download-<link name>... in the database folder.
     */
    public const STAGING_PREFIX = '.download-';
    /** Installed files are named <link name>--<file name>, for example security-pro-ip-security-v4--db-ip-security.mmdb. */
    public const NAME_SEPARATOR = '--';
    public const LOCK_FILE = '.update.lock';
    public const DOWNLOAD_TIMEOUT = 21600;
    public const STATUS_TIMEOUT = 30;
    public const SPACE_MARGIN = 104857600;
    /** Moving a file into place is tried this often, this many microseconds apart, while the old file is in use. */
    public const INSTALL_ATTEMPTS = 5;
    public const INSTALL_RETRY_DELAY = 200000;

    public const CYCLE_DAILY = 'daily';
    public const CYCLE_WEEKLY = 'weekly';

    public const RESULT_UPDATED = 'updated';
    public const RESULT_NO_CHANGE = 'no_change';
    public const RESULT_UP_TO_DATE = 'up_to_date';
    public const RESULT_FAILED = 'failed';

    /**
     * @var string
     */
    private $folder;

    /**
     * @var DownloadLink[]
     */
    private $links;

    /**
     * @var string
     */
    private $cycle;

    /**
     * @var HttpTransport
     */
    private $transport;

    /**
     * @var StateStore
     */
    private $store;

    /**
     * @var callable
     */
    private $clock;

    /**
     * @param string $folder Absolute database folder.
     * @param DownloadLink[] $links
     * @param string $cycle CYCLE_DAILY or CYCLE_WEEKLY
     * @param HttpTransport|null $transport
     * @param StateStore|null $store
     * @param callable|null $clock Returns the current Unix time.
     */
    public function __construct(
        $folder,
        array $links,
        $cycle,
        $transport = null,
        $store = null,
        $clock = null
    ) {
        $this->folder = rtrim($folder, '/\\');
        $this->links = $links;
        $this->cycle = $cycle === self::CYCLE_DAILY ? self::CYCLE_DAILY : self::CYCLE_WEEKLY;
        $this->transport = $transport ?: new HttpTransport();
        $this->store = $store ?: new StateStore();
        $this->clock = $clock ?: 'time';
    }

    /**
     * @param bool $force Download every product, even when no new release is out.
     * @return array[] State of each product after the run, keyed by product.
     * @throws UpdateException When the folder cannot be used or another run is busy.
     */
    public function run($force = false)
    {
        if (empty($this->links)) {
            return [];
        }

        if (!is_dir($this->folder) && !@mkdir($this->folder, 0755, true) && !is_dir($this->folder)) {
            throw new UpdateException(UpdateException::FOLDER_NOT_WRITABLE, [$this->folder]);
        }

        if (!is_writable($this->folder)) {
            throw new UpdateException(UpdateException::FOLDER_NOT_WRITABLE, [$this->folder]);
        }

        $lock = @fopen($this->folder . DIRECTORY_SEPARATOR . self::LOCK_FILE, 'c');

        if ($lock === false) {
            throw new UpdateException(UpdateException::FOLDER_NOT_WRITABLE, [$this->folder]);
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new UpdateException(UpdateException::BUSY);
        }

        try {
            $status = $this->fetchStatus();
            $results = [];

            foreach ($this->links as $link) {
                $results[$link->getProduct()] = $this->updateOne($link, $status, $force);
            }
        } finally {
            DatabaseSet::resetShared();
            TrafficQuality::reset();
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $results;
    }

    /**
     * The release time of a product in the status endpoint for the update cycle,
     * or null when unknown.
     *
     * @param array|null $status Decoded status endpoint response.
     * @param string $cycle
     * @return string|null
     */
    public static function releaseTime($status, DownloadLink $link, $cycle)
    {
        $entry = $link->getStatusEntry();

        if (!is_array($status) || $entry === null) {
            return null;
        }

        list($section, $product) = $entry;
        $key = $cycle === self::CYCLE_DAILY ? 'lastDailyUpdate' : 'lastWeeklyUpdate';

        if (!isset($status[$section][$product][$key]) || !is_string($status[$section][$product][$key])) {
            return null;
        }

        $time = trim($status[$section][$product][$key]);

        return $time === '' ? null : $time;
    }

    /**
     * @return array|null The decoded status endpoint, or null when it cannot be read.
     */
    private function fetchStatus()
    {
        try {
            $response = $this->transport->get(self::STATUS_URL, self::STATUS_TIMEOUT);
        } catch (\Exception $e) {
            return null;
        }

        if ($response['status'] !== 200) {
            return null;
        }

        $status = json_decode($response['data'], true);

        return is_array($status) ? $status : null;
    }

    /**
     * @param array|null $status
     * @param bool $force
     * @return array The new state.
     */
    private function updateOne(DownloadLink $link, $status, $force)
    {
        $now = (int) call_user_func($this->clock);
        $state = $this->store->get($link->getProduct());
        $releaseTime = self::releaseTime($status, $link, $this->cycle);

        $state['product'] = $link->getProduct();
        $state['folder'] = $this->folder;
        $state['last_check'] = $now;

        if ($link->getKey() === null) {
            $state['result'] = self::RESULT_FAILED;
            $state['failures'] = (isset($state['failures']) ? (int) $state['failures'] : 0) + 1;
            $state['error'] = ['reason' => UpdateException::NO_KEY, 'params' => []];
            $this->store->set($link->getProduct(), $state);

            return $state;
        }

        if (!$force && $this->isInstalled($link, $state) && !$this->isDue($state, $releaseTime, $now)) {
            $state['result'] = self::RESULT_UP_TO_DATE;
            $this->store->set($link->getProduct(), $state);

            return $state;
        }

        try {
            $installed = $this->downloadAndInstall($link, $state);

            $state['result'] = $installed['changed'] ? self::RESULT_UPDATED : self::RESULT_NO_CHANGE;
            $state['files'] = $installed['files'];
            $state['build_epoch'] = $installed['build_epoch'];
            $state['last_download'] = $now;
            $state['release_time'] = $releaseTime;
            $state['failures'] = 0;
            unset($state['error']);

            if ($installed['changed']) {
                $state['last_update'] = $now;
            }
        } catch (\Exception $e) {
            $state['result'] = self::RESULT_FAILED;
            $state['failures'] = (isset($state['failures']) ? (int) $state['failures'] : 0) + 1;
            $keys = $this->keys();
            $params = $e instanceof UpdateException ? $e->getParams() : [$e->getMessage()];
            $state['error'] = [
                'reason' => $e instanceof UpdateException ? $e->getReason() : UpdateException::DOWNLOAD_FAILED,
                'params' => array_map(function ($param) use ($keys) {
                    return DownloadLink::hideKeys((string) $param, $keys);
                }, $params),
            ];
        }

        $this->store->set($link->getProduct(), $state);

        return $state;
    }

    /**
     * @param array $state
     * @param string|null $releaseTime
     * @param int $now
     * @return bool
     */
    private function isDue(array $state, $releaseTime, $now)
    {
        if ($releaseTime !== null) {
            return !isset($state['release_time']) || $state['release_time'] !== $releaseTime;
        }

        // unknown product, or the status endpoint could not be read: once per cycle
        $cycleSeconds = $this->cycle === self::CYCLE_DAILY ? 86400 : 604800;

        return empty($state['last_download']) || $now - (int) $state['last_download'] >= $cycleSeconds - 3600;
    }

    /**
     * @param array $state
     * @return bool
     */
    private function isInstalled(DownloadLink $link, array $state)
    {
        if (empty($state['files']) || !is_array($state['files'])) {
            return false;
        }

        foreach (array_keys($state['files']) as $name) {
            if (!is_file($this->installedPath($link, $name))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The plugin creates no subfolders: Matomo's System Check would list them
     * as folders to delete. Installed files sit in the database folder itself.
     *
     * @param string $name File name inside the archive.
     * @return string
     */
    private function installedPath(DownloadLink $link, $name)
    {
        return $this->folder . DIRECTORY_SEPARATOR . self::installedName($link->getFolderName(), $name);
    }

    /**
     * @param string $linkName For example "security-pro-ip-security-v4"
     * @param string $fileName For example "db-ip-security.mmdb"
     * @return string For example "security-pro-ip-security-v4--db-ip-security.mmdb"
     */
    public static function installedName($linkName, $fileName)
    {
        return $linkName . self::NAME_SEPARATOR . basename((string) $fileName);
    }

    /**
     * @return string Path prefix of the link's downloads in progress.
     */
    private function stagingPrefix(DownloadLink $link)
    {
        return $this->folder . DIRECTORY_SEPARATOR . self::STAGING_PREFIX . $link->getFolderName();
    }

    /**
     * Removes the hidden files of a download in progress, and any link with such a name.
     *
     * @param string $folder
     * @param string $linkName
     */
    public static function removeStagingFiles($folder, $linkName)
    {
        $prefix = self::STAGING_PREFIX . $linkName;

        foreach (scandir($folder) ?: [] as $entry) {
            $path = $folder . DIRECTORY_SEPARATOR . $entry;

            if (strpos($entry, $prefix) === 0 && (is_file($path) || is_link($path))) {
                @unlink($path);
            }
        }
    }

    /**
     * @return string[] The keys of all links, hidden in every message.
     */
    private function keys()
    {
        $keys = [];

        foreach ($this->links as $link) {
            if ($link->getKey() !== null) {
                $keys[] = $link->getKey();
            }
        }

        return $keys;
    }

    /**
     * @param array $state
     * @return array ['changed' => bool, 'files' => string[] name => sha256, 'build_epoch' => int]
     * @throws \Exception
     */
    private function downloadAndInstall(DownloadLink $link, array $state)
    {
        $staging = $this->stagingPrefix($link);
        $zipFile = $staging . '.zip';

        // leftovers of an interrupted run, and any link someone placed with such a name: writing
        // to a fresh file never goes through a link
        self::removeStagingFiles($this->folder, $link->getFolderName());

        try {
            $this->transport->download($link->getUrl(), $zipFile, self::DOWNLOAD_TIMEOUT);

            $extracted = $this->extractAndVerify($zipFile, $staging);
            @unlink($zipFile);

            $unchanged = isset($state['files']) && $state['files'] == $extracted['files'] && $this->isInstalled($link, $state);

            if ($unchanged) {
                return ['changed' => false, 'files' => $extracted['files'], 'build_epoch' => $extracted['build_epoch']];
            }

            // this process may have the old files open (for example a scheduled task run that
            // tracked or archived before); close them so they can be replaced
            DatabaseSet::resetShared();
            TrafficQuality::reset();

            foreach ($extracted['paths'] as $name => $path) {
                $installed = $this->installedPath($link, $name);

                if (!self::installFile($path, $installed, $staging . self::NAME_SEPARATOR . $name . '.old')) {
                    throw new UpdateException(UpdateException::CANNOT_INSTALL, [$installed]);
                }
            }

            // files of an earlier release that the new one no longer has
            $prefix = $link->getFolderName() . self::NAME_SEPARATOR;

            foreach (scandir($this->folder) ?: [] as $entry) {
                $old = $this->folder . DIRECTORY_SEPARATOR . $entry;

                if (
                    strpos($entry, $prefix) === 0 && strtolower(substr($entry, -5)) === '.mmdb'
                    && !isset($extracted['files'][substr($entry, strlen($prefix))]) && (is_file($old) || is_link($old))
                ) {
                    @unlink($old);
                }
            }

            return ['changed' => true, 'files' => $extracted['files'], 'build_epoch' => $extracted['build_epoch']];
        } finally {
            self::removeStagingFiles($this->folder, $link->getFolderName());
        }
    }

    /**
     * Moves a checked file into place. A rename replaces the old file (or a link with that name)
     * without following it, and readers that have the old file open keep reading it.
     *
     * Windows does not replace a file that another process has open. There the old file is first
     * renamed to a hidden name, which works while it is open because PHP 7.3 and newer open files
     * with delete sharing, and the new file takes its place. The hidden old file goes away when the
     * last reader closes it, or is removed by a later run. On PHP 7.2 under Windows neither rename
     * works while the file is open; the old file stays in use and a later run installs the new one.
     *
     * @param string $from Checked file next to the download.
     * @param string $to Installed path.
     * @param string $hiddenOld Hidden name for the old file while it is still open.
     * @return bool
     */
    private static function installFile($from, $to, $hiddenOld)
    {
        for ($attempt = 1; $attempt <= self::INSTALL_ATTEMPTS; $attempt++) {
            if (@rename($from, $to)) {
                return true;
            }

            if ((is_file($to) || is_link($to)) && @rename($to, $hiddenOld)) {
                if (@rename($from, $to)) {
                    @unlink($hiddenOld);
                    return true;
                }

                // put the old file back
                @rename($hiddenOld, $to);
            }

            if ($attempt < self::INSTALL_ATTEMPTS) {
                usleep(self::INSTALL_RETRY_DELAY);
            }
        }

        return false;
    }

    /**
     * Extracts the .mmdb files of the archive into hidden files next to the
     * download and checks them.
     *
     * @param string $zipFile
     * @param string $staging Path prefix of the hidden files.
     * @return array ['files' => name => sha256, 'paths' => name => staged path, 'build_epoch' => int]
     * @throws UpdateException
     */
    private function extractAndVerify($zipFile, $staging)
    {
        if (!class_exists('ZipArchive')) {
            throw new UpdateException(UpdateException::NO_ZIP_EXTENSION);
        }

        $archive = new \ZipArchive();

        if ($archive->open($zipFile) !== true) {
            throw new UpdateException(UpdateException::NOT_AN_ARCHIVE, [DownloadLink::hideKeys(self::responseSnippet($zipFile), $this->keys())]);
        }

        try {
            $databases = [];
            $checksumIndex = null;
            $totalSize = 0;

            for ($i = 0; $i < $archive->numFiles; $i++) {
                $entry = $archive->statIndex($i);

                if ($entry === false || substr($entry['name'], -1) === '/') {
                    continue;
                }

                $name = basename(str_replace('\\', '/', $entry['name']));

                if (strtolower($name) === 'checksum.txt') {
                    $checksumIndex = $i;
                } elseif (strtolower(substr($name, -5)) === '.mmdb' && $name[0] !== '.') {
                    $databases[$name] = $entry;
                    $totalSize += (int) $entry['size'];
                }
            }

            if (empty($databases)) {
                throw new UpdateException(UpdateException::NO_DATABASE_IN_ARCHIVE);
            }

            if ($checksumIndex === null) {
                throw new UpdateException(UpdateException::NO_CHECKSUM_FILE);
            }

            // a checksum file is a few lines; never read more than 1 MB of it
            $checksums = self::parseChecksums((string) $archive->getFromIndex($checksumIndex, 1048576));

            $free = @disk_free_space($this->folder);

            if ($free !== false && $free < $totalSize + self::SPACE_MARGIN) {
                throw new UpdateException(UpdateException::NOT_ENOUGH_SPACE, [
                    self::megabytes($totalSize + self::SPACE_MARGIN),
                    self::megabytes($free),
                    $this->folder,
                ]);
            }

            $files = [];
            $paths = [];
            $buildEpoch = 0;

            foreach ($databases as $name => $entry) {
                if (!isset($checksums[$name])) {
                    throw new UpdateException(UpdateException::NO_CHECKSUM_FOR_FILE, [$name]);
                }

                $path = $staging . self::NAME_SEPARATOR . $name . '.part';
                self::extractEntry($archive, $entry['name'], $path, (int) $entry['size']);

                $hash = hash_file('sha256', $path);

                if ($hash === false || strtolower($hash) !== $checksums[$name]) {
                    throw new UpdateException(UpdateException::CHECKSUM_MISMATCH, [$name]);
                }

                try {
                    $reader = new Reader($path);
                    $metadata = $reader->metadata();
                    $reader->close();
                } catch (\Exception $e) {
                    throw new UpdateException(UpdateException::NOT_AN_IPGEOLOCATION_DATABASE, [$name]);
                }

                if (DatabaseSet::kindOf($metadata->databaseType) === null) {
                    throw new UpdateException(UpdateException::NOT_AN_IPGEOLOCATION_DATABASE, [$name]);
                }

                $files[$name] = strtolower($hash);
                $paths[$name] = $path;
                $buildEpoch = max($buildEpoch, (int) $metadata->buildEpoch);
            }

            ksort($files);

            return ['files' => $files, 'paths' => $paths, 'build_epoch' => $buildEpoch];
        } finally {
            $archive->close();
        }
    }

    /**
     * Copies one archive entry to a file, never more than the size the archive
     * declares (the disk space check is based on those sizes).
     *
     * @param string $entryName
     * @param string $path
     * @param int $size Declared uncompressed size.
     * @throws UpdateException
     */
    private static function extractEntry(\ZipArchive $archive, $entryName, $path, $size)
    {
        $in = $archive->getStream($entryName);
        $out = @fopen($path, 'wb');

        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            throw new UpdateException(UpdateException::FOLDER_NOT_WRITABLE, [$path]);
        }

        $copied = stream_copy_to_stream($in, $out, $size + 1);
        fclose($in);
        fclose($out);

        if ($copied === false) {
            throw new UpdateException(UpdateException::FOLDER_NOT_WRITABLE, [$path]);
        }

        if ($copied !== $size) {
            throw new UpdateException(UpdateException::CHECKSUM_MISMATCH, [basename($entryName)]);
        }
    }

    /**
     * checksum.txt lines: "<sha256>  <file name>".
     *
     * @param string $content
     * @return string[] File name => lower case sha256
     */
    public static function parseChecksums($content)
    {
        $checksums = [];

        foreach (preg_split('/\R/', $content) as $line) {
            if (preg_match('/^\s*([0-9a-fA-F]{64})\s+\*?(.+?)\s*$/', $line, $match)) {
                $checksums[basename(str_replace('\\', '/', $match[2]))] = strtolower($match[1]);
            }
        }

        return $checksums;
    }

    /**
     * The start of a download that is not a ZIP file, for example an error
     * message from the server. Keys are hidden.
     *
     * @param string $file
     * @return string
     */
    private static function responseSnippet($file)
    {
        $start = @file_get_contents($file, false, null, 0, 300);

        if (!is_string($start) || $start === '') {
            return '';
        }

        $start = preg_replace('/[^\P{C}\n]+/u', ' ', $start);

        if (!is_string($start)) {
            return '';
        }

        return DownloadLink::hideKeys(trim(preg_replace('/\s+/', ' ', $start)));
    }

    /**
     * @param int|float $bytes
     * @return string
     */
    private static function megabytes($bytes)
    {
        return number_format($bytes / 1048576, 0, '.', ',') . ' MB';
    }
}
