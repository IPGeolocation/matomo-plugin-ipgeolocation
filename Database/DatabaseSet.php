<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Database;

/**
 * The IPGeolocation.io database files (MMDB) in the database folder.
 *
 * Files are read from the folder itself, not from subfolders: Matomo's System
 * Check lists unknown subfolders of its own folder as folders to delete. Names
 * starting with a dot are skipped (downloads in progress), and so are files
 * whose database type does not start with "ipgeolocation.io" (for example
 * DB-IP or MaxMind files).
 *
 * Every file is sorted into a kind by its database type, so each feature only
 * looks up the files it can use.
 */
class DatabaseSet
{
    public const DATABASE_TYPE_PREFIX = 'ipgeolocation.io';

    /** Location, ISP, ASN and company data: "ipgeolocation.io Database". */
    public const KIND_LOCATION = 'location';
    /** "ipgeolocation.io IP-Security Database" */
    public const KIND_SECURITY = 'security';
    /** "ipgeolocation.io Residential Database" */
    public const KIND_RESIDENTIAL_PROXY = 'residential_proxy';
    /** "ipgeolocation.io IP Hosting Database" */
    public const KIND_HOSTING = 'hosting';

    public const PROBLEM_FOLDER_NOT_FOUND = 'folder_not_found';
    public const PROBLEM_CANNOT_OPEN = 'cannot_open';

    /**
     * The MaxMind DB reader that Matomo includes. Matomo for WordPress ships the same library
     * under its own namespace so it does not clash with other WordPress plugins; Matomo
     * On-Premise ships it under the library's own name.
     */
    public const READER_CLASSES = ['Matomo\\Dependencies\\MaxMind\\Db\\Reader', 'MaxMind\\Db\\Reader'];

    /**
     * @var string|null Reader class found in this process.
     */
    private static $readerClass = null;

    /**
     * Shared sets are opened again after this many seconds, so long running
     * processes pick up updated files.
     */
    public const SHARED_SET_LIFETIME = 300;

    /**
     * @var array[] Keyed by folder: ['set' => DatabaseSet, 'created' => int]
     */
    private static $shared = [];

    /**
     * @var string
     */
    private $folder;

    /**
     * @var object[]|null MaxMind DB readers keyed by file path, in path order.
     */
    private $readers = null;

    /**
     * @var string[] Kind of each opened file, keyed by file path.
     */
    private $kinds = [];

    /**
     * @var array[] Each entry: ['path' => string, 'problem' => string, 'message' => string]
     */
    private $problems = [];

    /**
     * @var string[] Path => database type of .mmdb files that are not IPGeolocation.io databases.
     */
    private $ignored = [];

    /**
     * @var array[] Last lookup per kind: ['ip' => string, 'records' => array[]]
     */
    private $lastLookups = [];

    /**
     * @param string $folder Absolute path of the database folder.
     */
    public function __construct($folder)
    {
        $this->folder = $folder;
    }

    /**
     * One set per folder and process, shared by the location provider, the
     * traffic quality columns and the traffic exclusion, so each file is opened
     * once per tracking request and each IP is looked up once.
     *
     * @param string $folder
     * @return DatabaseSet
     */
    public static function forFolder($folder)
    {
        $now = time();

        if (isset(self::$shared[$folder]) && $now - self::$shared[$folder]['created'] < self::SHARED_SET_LIFETIME) {
            return self::$shared[$folder]['set'];
        }

        if (isset(self::$shared[$folder])) {
            self::$shared[$folder]['set']->close();
        }

        self::$shared[$folder] = ['set' => new self($folder), 'created' => $now];

        return self::$shared[$folder]['set'];
    }

    /**
     * Closes the shared sets, for example after new files were installed.
     */
    public static function resetShared()
    {
        foreach (self::$shared as $entry) {
            $entry['set']->close();
        }

        self::$shared = [];
    }

    /**
     * @return string
     */
    public function getFolder()
    {
        return $this->folder;
    }

    /**
     * Looks the IP up in every database of one kind and returns the records
     * found, in file order. Files that do not have the IP, or cannot read this
     * kind of address, add nothing.
     *
     * @param string $ip
     * @param string $kind One of the KIND_* constants.
     * @return array[]
     */
    public function lookup($ip, $kind)
    {
        if (isset($this->lastLookups[$kind]) && $this->lastLookups[$kind]['ip'] === $ip) {
            return $this->lastLookups[$kind]['records'];
        }

        $records = [];

        foreach ($this->getReaders($kind) as $reader) {
            try {
                $record = $reader->get($ip);
            } catch (\Throwable $e) {
                // invalid address, or an IPv6 address in an IPv4-only file
                continue;
            }

            if (is_array($record) && !empty($record)) {
                $records[] = $record;
            }
        }

        $this->lastLookups[$kind] = ['ip' => $ip, 'records' => $records];

        return $records;
    }

    /**
     * @param string|null $kind Only files of this kind; null for all files.
     * @return object[] MaxMind DB readers keyed by file path.
     */
    public function getReaders($kind = null)
    {
        $this->openOnce();

        if ($kind === null) {
            return $this->readers;
        }

        $readers = [];

        foreach ($this->readers as $path => $reader) {
            if ($this->kinds[$path] === $kind) {
                $readers[$path] = $reader;
            }
        }

        return $readers;
    }

    /**
     * @param string $kind
     * @return bool
     */
    public function hasKind($kind)
    {
        $this->openOnce();

        return in_array($kind, $this->kinds, true);
    }

    /**
     * Problems found while opening the folder: a missing folder, or files that
     * cannot be read. Files of other vendors are not problems (see getIgnoredFiles).
     *
     * @return array[]
     */
    public function getProblems()
    {
        $this->openOnce();

        return $this->problems;
    }

    /**
     * @return string[] Path => database type of .mmdb files that are not IPGeolocation.io databases.
     */
    public function getIgnoredFiles()
    {
        $this->openOnce();

        return $this->ignored;
    }

    /**
     * Metadata of each opened database, keyed by file path.
     *
     * @return array[] Each entry: ['kind' => string, 'type' => string, 'description' => string, 'build_epoch' => int]
     */
    public function getDatabaseInfo()
    {
        $info = [];

        foreach ($this->getReaders() as $path => $reader) {
            $metadata = $reader->metadata();
            $description = '';

            if (is_array($metadata->description) && isset($metadata->description['en'])) {
                $description = (string) $metadata->description['en'];
            }

            $info[$path] = [
                'kind' => $this->kinds[$path],
                'type' => (string) $metadata->databaseType,
                'description' => $description,
                'build_epoch' => (int) $metadata->buildEpoch,
            ];
        }

        return $info;
    }

    public function close()
    {
        if (!empty($this->readers)) {
            foreach ($this->readers as $reader) {
                try {
                    $reader->close();
                } catch (\Throwable $e) {
                    // already closed
                }
            }
        }

        $this->readers = null;
        $this->kinds = [];
        $this->problems = [];
        $this->ignored = [];
        $this->lastLookups = [];
    }

    /**
     * The kind of an IPGeolocation.io database type, or null for other vendors.
     *
     * @param string $databaseType
     * @return string|null
     */
    public static function kindOf($databaseType)
    {
        $type = strtolower((string) $databaseType);

        if (strpos($type, self::DATABASE_TYPE_PREFIX) !== 0) {
            return null;
        }

        if (strpos($type, 'security') !== false) {
            return self::KIND_SECURITY;
        }

        if (strpos($type, 'residential') !== false) {
            return self::KIND_RESIDENTIAL_PROXY;
        }

        if (strpos($type, 'hosting') !== false) {
            return self::KIND_HOSTING;
        }

        return self::KIND_LOCATION;
    }

    /**
     * Opens a database file with the MaxMind DB reader that Matomo includes.
     *
     * @param string $file
     * @param string[] $classes Reader classes to try, in order.
     * @return object
     * @throws \RuntimeException When Matomo includes none of them.
     */
    public static function openReader($file, array $classes = self::READER_CLASSES)
    {
        $class = self::readerClass($classes);

        return new $class($file);
    }

    /**
     * @param string[] $classes
     * @return string
     */
    private static function readerClass(array $classes)
    {
        $isDefault = $classes === self::READER_CLASSES;

        if ($isDefault && self::$readerClass !== null) {
            return self::$readerClass;
        }

        foreach ($classes as $class) {
            if (class_exists($class)) {
                if ($isDefault) {
                    self::$readerClass = $class;
                }

                return $class;
            }
        }

        throw new \RuntimeException('The MaxMind DB reader that Matomo includes was not found.');
    }

    /**
     * The .mmdb files in a folder (not in subfolders), sorted by name.
     *
     * @param string $folder
     * @return string[]
     */
    public static function findFiles($folder)
    {
        $files = self::mmdbFilesIn($folder);
        sort($files, SORT_STRING);

        return $files;
    }

    private function openOnce()
    {
        if ($this->readers !== null) {
            return;
        }

        $this->readers = [];

        if (!is_dir($this->folder)) {
            $this->problems[] = ['path' => $this->folder, 'problem' => self::PROBLEM_FOLDER_NOT_FOUND, 'message' => ''];
            return;
        }

        foreach (self::findFiles($this->folder) as $file) {
            $this->openFile($file);
        }
    }

    /**
     * @param string $file
     */
    private function openFile($file)
    {
        try {
            $reader = self::openReader($file);
        } catch (\Throwable $e) {
            $this->problems[] = ['path' => $file, 'problem' => self::PROBLEM_CANNOT_OPEN, 'message' => $e->getMessage()];
            return;
        }

        $type = (string) $reader->metadata()->databaseType;
        $kind = self::kindOf($type);

        if ($kind === null) {
            $reader->close();
            $this->ignored[$file] = $type;
            return;
        }

        $this->readers[$file] = $reader;
        $this->kinds[$file] = $kind;
    }

    /**
     * @param string $folder
     * @return string[]
     */
    private static function mmdbFilesIn($folder)
    {
        $files = [];

        foreach (self::entriesOf($folder) as $entry) {
            $path = $folder . DIRECTORY_SEPARATOR . $entry;

            if (strtolower(substr($entry, -5)) === '.mmdb' && is_file($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * Folder entries, without "." and "..", and without names that start with
     * a dot (downloads in progress use such names).
     *
     * @param string $folder
     * @return string[]
     */
    private static function entriesOf($folder)
    {
        $entries = @scandir($folder);

        if (empty($entries)) {
            return [];
        }

        return array_values(array_filter($entries, function ($entry) {
            return $entry !== '' && $entry[0] !== '.';
        }));
    }
}
