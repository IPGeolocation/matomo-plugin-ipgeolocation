<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;
use Piwik\Plugins\IPGeolocation\Database\TrafficClassifier;

/**
 * Traffic type and threat score of an IP, from the databases in the database
 * folder. Used by the two visit columns and by the traffic exclusion, which all
 * run in the same tracking request, so the result of the last IP is kept.
 */
class TrafficQuality
{
    /**
     * @var array|null ['folder' => string, 'ip' => string, 'result' => array|null]
     */
    private static $last = null;

    /**
     * @param string $ip
     * @param DatabaseSet|null $databases Null for the configured database folder.
     * @return array|null Result of TrafficClassifier::classify(), or null when
     *                    no IP Security, Residential Proxy or IP Hosting database
     *                    is installed or the IP is empty.
     */
    public static function forIp($ip, ?DatabaseSet $databases = null)
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        if ($databases === null) {
            $databases = DatabaseSet::forFolder((new SystemSettings())->getDatabaseFolder());
        }

        if (self::$last !== null && self::$last['folder'] === $databases->getFolder() && self::$last['ip'] === $ip) {
            return self::$last['result'];
        }

        $result = null;

        if (self::hasTrafficDatabases($databases)) {
            $result = TrafficClassifier::classify(
                $databases->lookup($ip, DatabaseSet::KIND_SECURITY),
                $databases->lookup($ip, DatabaseSet::KIND_RESIDENTIAL_PROXY),
                $databases->lookup($ip, DatabaseSet::KIND_HOSTING),
                $databases->lookup($ip, DatabaseSet::KIND_LOCATION)
            );
        }

        self::$last = ['folder' => $databases->getFolder(), 'ip' => $ip, 'result' => $result];

        return $result;
    }

    /**
     * @return bool
     */
    public static function hasTrafficDatabases(DatabaseSet $databases)
    {
        return $databases->hasKind(DatabaseSet::KIND_SECURITY)
            || $databases->hasKind(DatabaseSet::KIND_RESIDENTIAL_PROXY)
            || $databases->hasKind(DatabaseSet::KIND_HOSTING);
    }

    public static function reset()
    {
        self::$last = null;
    }
}
