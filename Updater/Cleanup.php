<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Updater;

/**
 * Removes what the plugin created when it is uninstalled: the files it
 * downloaded, unfinished downloads, its lock file and its records in the
 * option table. Files a person copied into the database folder are left alone.
 *
 * Matomo removes the plugin's settings before the plugin's uninstall step
 * runs, so the folders come from the download records, which store the folder
 * each product was installed in.
 */
class Cleanup
{
    /**
     * @var StateStore
     */
    private $store;

    /**
     * @param StateStore|null $store
     */
    public function __construct($store = null)
    {
        $this->store = $store ?: new StateStore();
    }

    /**
     * @return string[] Paths that were removed.
     */
    public function run()
    {
        $removed = [];
        $folders = [];

        foreach ($this->store->getAll() as $state) {
            if (empty($state['folder']) || empty($state['product']) || !is_string($state['folder'])) {
                continue;
            }

            $folder = rtrim($state['folder'], '/\\');
            $folders[$folder] = true;

            $product = (string) $state['product'];

            // same rule as for download links: plain path segments only
            if (!preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $product) || preg_match('#(^|/)\.{1,2}(/|$)#', $product)) {
                continue;
            }

            $linkName = str_replace('/', '-', $product);
            $files = isset($state['files']) && is_array($state['files']) ? array_keys($state['files']) : [];

            foreach ($files as $name) {
                $name = basename((string) $name);

                if ($name === '' || $name[0] === '.') {
                    continue;
                }

                // removing a link removes the link only, never what it points to
                $path = $folder . DIRECTORY_SEPARATOR . DatabaseUpdater::installedName($linkName, $name);

                if ((is_file($path) || is_link($path)) && @unlink($path)) {
                    $removed[] = $path;
                }
            }

            if (is_dir($folder)) {
                DatabaseUpdater::removeStagingFiles($folder, $linkName);
            }
        }

        foreach (array_keys($folders) as $folder) {
            // folder used for downloads in progress by earlier development versions
            $staging = $folder . DIRECTORY_SEPARATOR . DatabaseUpdater::STAGING_FOLDER;

            if (is_dir($staging) || is_link($staging)) {
                self::removeTree($staging);
                $removed[] = $staging;
            }

            $lock = $folder . DIRECTORY_SEPARATOR . DatabaseUpdater::LOCK_FILE;

            if (is_file($lock) && @unlink($lock)) {
                $removed[] = $lock;
            }

            // only when nothing else is left in it
            if (is_dir($folder) && @rmdir($folder)) {
                $removed[] = $folder;
            }
        }

        $this->store->deleteAll();

        return $removed;
    }

    /**
     * @param string $folder
     */
    private static function removeTree($folder)
    {
        // remove a link itself, never what it points to
        if (is_link($folder)) {
            @unlink($folder);
            return;
        }

        foreach (scandir($folder) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $folder . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($folder);
    }
}
