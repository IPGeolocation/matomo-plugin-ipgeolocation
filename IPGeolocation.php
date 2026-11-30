<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Common;
use Piwik\Log;
use Piwik\Plugins\IPGeolocation\Database\TrafficClassifier;
use Piwik\Plugins\IPGeolocation\LocationProvider\IPGeolocation as IPGeolocationProvider;
use Piwik\Plugins\IPGeolocation\Updater\Cleanup;
use Piwik\Plugins\UserCountry\LocationProvider;
use Piwik\Tracker\Request;

class IPGeolocation extends \Piwik\Plugin
{
    public function registerEvents()
    {
        return [
            'Tracker.isExcludedVisit' => 'isExcludedVisit',
        ];
    }

    /**
     * Location providers and visit columns are used while tracking, so this
     * plugin has to be loaded by the tracker (the core GeoIp2 plugin does the same).
     *
     * @return bool
     */
    public function isTrackerPlugin()
    {
        return true;
    }

    /**
     * Matomo's own GeoIP providers for DB-IP and MaxMind files, in the order
     * they are tried when this plugin is deactivated.
     */
    private const FALLBACK_PROVIDER_IDS = ['geoip2php', 'geoip2server'];

    /**
     * When our provider was in use, switches Matomo to its own DB-IP / MaxMind
     * provider if that provider's database is installed and works, so visits
     * keep a city-level location. Otherwise switches to Matomo's default
     * provider, as the core GeoIp2 plugin does when it is deactivated. Either
     * way Matomo does not keep pointing at a provider that is gone.
     */
    public function deactivate()
    {
        if (LocationProvider::getCurrentProviderId() !== IPGeolocationProvider::ID) {
            return;
        }

        LocationProvider::setCurrentProvider(self::fallbackProviderId());
    }

    /**
     * @return string
     */
    private static function fallbackProviderId()
    {
        foreach (self::FALLBACK_PROVIDER_IDS as $providerId) {
            try {
                // null when the provider's plugin is off or its database file is not found
                $provider = LocationProvider::getProviderById($providerId);

                // isWorking() looks up a test IP and returns true or an error message
                if ($provider !== null && $provider->isWorking() === true) {
                    return $providerId;
                }
            } catch (\Throwable $e) {
                // try the next provider
            }
        }

        return LocationProvider::getDefaultProviderId();
    }

    /**
     * Removes the downloaded database files and the plugin's records. Matomo
     * itself removes the settings, the two visit columns and the plugin files.
     */
    public function uninstall()
    {
        try {
            (new Cleanup())->run();
        } catch (\Exception $e) {
            Log::warning('IPGeolocation: cleanup during uninstall failed: %s', $e->getMessage());
        }
    }

    /**
     * Drops tracking requests from the traffic types chosen under General
     * settings > IPGeolocation. Does nothing (and looks nothing up) when no
     * type and no threat score is chosen.
     *
     * Uses the full IP of the request, like Matomo's own spam prevention, also
     * when Matomo stores or enriches visits with the anonymized IP.
     *
     * @param bool|string $excluded
     */
    public function isExcludedVisit(&$excluded, Request $request)
    {
        if ($excluded) {
            return;
        }

        $settings = new SystemSettings();
        $types = $settings->getExcludedTrafficTypes();
        $minThreatScore = $settings->getExcludedThreatScore();

        if (empty($types) && $minThreatScore === null) {
            return;
        }

        $result = TrafficQuality::forIp($request->getIpString());

        if ($result === null) {
            return;
        }

        $reason = TrafficClassifier::exclusionReason($result, $types, $minThreatScore);

        if ($reason !== null) {
            Common::printDebug('Excluding visit: IPGeolocation.io traffic type or threat score (' . $reason . ')');
            $excluded = 'excluded: ipgeolocation ' . $reason;
        }
    }
}
