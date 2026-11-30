<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\LocationProvider;

use Piwik\Piwik;
use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;
use Piwik\Plugins\IPGeolocation\Database\RecordMapper;
use Piwik\Plugins\IPGeolocation\Status;
use Piwik\Plugins\IPGeolocation\SystemSettings;
use Piwik\Plugins\UserCountry\LocationProvider;

/**
 * Looks visitors up in the IPGeolocation.io location, ISP, ASN and company
 * databases (MMDB files) in the database folder.
 */
class IPGeolocation extends LocationProvider
{
    public const ID = 'ipgeolocation';
    public const TITLE = 'IPGeolocation.io (MMDB)';

    /**
     * Public IPs used to find out which fields the installed databases have.
     * A full database has all of them; one hit per file is enough.
     */
    public const PROBE_IPS = ['8.8.8.8', '1.1.1.1', '194.57.91.215', '2001:4860:4860::8888'];

    /**
     * @var SystemSettings|null
     */
    private $settings = null;

    /**
     * @var array|null
     */
    private $supportedInfo = null;

    /**
     * @param array $info Must have an 'ip' field.
     * @return array|false
     */
    public function getLocation($info)
    {
        $ip = $this->getIpFromInfo($info);

        if (empty($ip)) {
            return false;
        }

        $result = RecordMapper::toLocation($this->getDatabases()->lookup($ip, DatabaseSet::KIND_LOCATION));

        if (empty($result)) {
            return false;
        }

        $this->completeLocationResult($result);

        return $result;
    }

    /**
     * Available when the folder has at least one location, ISP, ASN or company database.
     *
     * @return bool
     */
    public function isAvailable()
    {
        return $this->getDatabases()->hasKind(DatabaseSet::KIND_LOCATION);
    }

    /**
     * @return bool|string True, or the reason the setup does not work (HTML).
     */
    public function isWorking()
    {
        $databases = $this->getDatabases();
        $messages = [];

        foreach ($databases->getProblems() as $problem) {
            $messages[] = $problem['problem'] === DatabaseSet::PROBLEM_FOLDER_NOT_FOUND
                ? Piwik::translate('IPGeolocation_FolderNotFound', [$problem['path']])
                : Piwik::translate('IPGeolocation_DatabaseCannotBeOpened', [$problem['path'], $problem['message']]);
        }

        if (!$databases->hasKind(DatabaseSet::KIND_LOCATION)) {
            $messages[] = Piwik::translate('IPGeolocation_NoLocationDatabaseFound', [$databases->getFolder()]);
        }

        if (!empty($messages)) {
            return implode('<br/>', array_map([Status::class, 'escape'], $messages));
        }

        return true;
    }

    /**
     * Matomo's base class gets the ID from getInfo(), which builds the whole
     * admin status block; tracking asks for the ID on every visit.
     *
     * @return string
     */
    public function getId()
    {
        return self::ID;
    }

    public function getInfo()
    {
        $settingsLink = '<a href="index.php?module=CoreAdminHome&action=generalSettings">';
        $docsLink = '<a href="https://ipgeolocation.io/documentation/databases.html" target="_blank" rel="noreferrer noopener">';

        return [
            'id' => self::ID,
            'title' => self::TITLE,
            'description' => Piwik::translate('IPGeolocation_ProviderDescription'),
            'install_docs' => Piwik::translate('IPGeolocation_InstallDocs', [$docsLink, '</a>', $settingsLink, '</a>']),
            'extra_message' => Status::renderAdminHtml($this->getDatabases(), $this->getSettings()),
            'order' => 3,
        ];
    }

    /**
     * Shown under Administration > Diagnostic > System Check while this
     * provider is in use: failed database updates, or updates that cannot run.
     *
     */
    public function getUsageWarning(): ?string
    {
        return Status::getUsageWarning($this->getSettings());
    }

    /**
     * Fields found in the installed databases, probed with a few public IPs.
     *
     * @return array
     */
    public function getSupportedLocationInfo()
    {
        if ($this->supportedInfo !== null) {
            return $this->supportedInfo;
        }

        $records = [];

        foreach ($this->getDatabases()->getReaders(DatabaseSet::KIND_LOCATION) as $reader) {
            foreach (self::PROBE_IPS as $ip) {
                try {
                    $record = $reader->get($ip);
                } catch (\Exception $e) {
                    continue;
                }

                if (is_array($record) && !empty($record)) {
                    $records[] = $record;
                    break;
                }
            }
        }

        $has = function ($path) use ($records) {
            foreach ($records as $record) {
                $value = $record;

                foreach ($path as $key) {
                    if (!is_array($value) || !array_key_exists($key, $value)) {
                        continue 2;
                    }

                    $value = $value[$key];
                }

                return true;
            }

            return false;
        };

        // current layout first, then the flat layout of older database files
        $hasCountry = $has(['location', 'country', 'code2']) || $has(['country_code2']);
        $hasAsOrganization = $has(['asn', 'organization']) || $has(['as_organization']) || $has(['organization']);

        $this->supportedInfo = [
            self::CONTINENT_CODE_KEY => $hasCountry,
            self::CONTINENT_NAME_KEY => $hasCountry,
            self::COUNTRY_CODE_KEY => $hasCountry,
            self::COUNTRY_NAME_KEY => $hasCountry,
            self::REGION_CODE_KEY => $has(['location', 'state', 'code']) || $has(['state_code']),
            self::REGION_NAME_KEY => $has(['location', 'state', 'name']) || $has(['state_prov']),
            self::CITY_NAME_KEY => $has(['location', 'city', 'name']) || $has(['city']),
            self::POSTAL_CODE_KEY => $has(['location', 'zipcode']) || $has(['zip_code']),
            self::LATITUDE_KEY => $has(['location', 'coordinates', 'latitude']) || $has(['latitude']),
            self::LONGITUDE_KEY => $has(['location', 'coordinates', 'longitude']) || $has(['longitude']),
            self::ISP_KEY => $has(['isp']) || $hasAsOrganization,
            self::ORG_KEY => $has(['company', 'name']) || $hasAsOrganization,
        ];

        return $this->supportedInfo;
    }

    /**
     * Same kind of data as the core GeoIP2 provider, so it can be used for
     * Matomo's location based security checks (login from a new country).
     */
    public function canBeUsedForLocationBasedSecurityChecks(): bool
    {
        return true;
    }

    /**
     * @return DatabaseSet
     */
    private function getDatabases()
    {
        return DatabaseSet::forFolder($this->getSettings()->getDatabaseFolder());
    }

    /**
     * @return SystemSettings
     */
    private function getSettings()
    {
        if ($this->settings === null) {
            $this->settings = new SystemSettings();
        }

        return $this->settings;
    }
}
