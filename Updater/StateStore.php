<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Updater;

use Piwik\Option;

/**
 * Download state of each product (last check, last release, last result),
 * kept in Matomo's option table.
 */
class StateStore
{
    public const OPTION_PREFIX = 'IPGeolocation_download_';
    public const OPTION_LAST_RUN = 'IPGeolocation_updater_last_run';

    /**
     * @param string $product
     * @return array
     */
    public function get($product)
    {
        $value = Option::get(self::OPTION_PREFIX . $product);
        $state = is_string($value) ? json_decode($value, true) : null;

        return is_array($state) ? $state : [];
    }

    /**
     * @param string $product
     * @param array $state
     */
    public function set($product, array $state)
    {
        Option::set(self::OPTION_PREFIX . $product, json_encode($state));
    }

    /**
     * @return array[] Every stored product state, including products whose link was removed since.
     */
    public function getAll()
    {
        $states = [];

        foreach (Option::getLike(self::likePattern(self::OPTION_PREFIX) . '%') as $value) {
            $state = is_string($value) ? json_decode($value, true) : null;

            if (is_array($state)) {
                $states[] = $state;
            }
        }

        return $states;
    }

    /**
     * Removes every option this plugin wrote.
     */
    public function deleteAll()
    {
        Option::deleteLike(self::likePattern(self::OPTION_PREFIX) . '%');
        Option::delete(self::OPTION_LAST_RUN);
    }

    /**
     * Escapes the LIKE wildcards in an option name prefix ("_" would match any character).
     *
     * @param string $prefix
     * @return string
     */
    private static function likePattern($prefix)
    {
        return addcslashes($prefix, '\\%_');
    }

    /**
     * @return array ['time' => int, 'cli' => bool] of the last time the scheduled update ran, or []
     */
    public function getLastRun()
    {
        $value = Option::get(self::OPTION_LAST_RUN);
        $run = is_string($value) ? json_decode($value, true) : null;

        return is_array($run) ? $run : [];
    }

    /**
     * @param int $time
     * @param bool $cli
     */
    public function setLastRun($time, $cli)
    {
        Option::set(self::OPTION_LAST_RUN, json_encode(['time' => (int) $time, 'cli' => (bool) $cli]));
    }
}
