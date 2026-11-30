<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Database;

use Piwik\Plugins\UserCountry\LocationProvider;

/**
 * Turns IPGeolocation.io database records into a Matomo location result.
 *
 * Record layouts (all IPGeolocation.io MMDB files):
 * - location databases: location.country.code2, location.state.code ("NL-FL"),
 *   location.city.name.en, location.coordinates.latitude/longitude, location.zipcode
 * - ISP databases: isp, asn (number as a string), as_organization
 * - ASN databases: asn.as_number, asn.organization
 * - company databases: company.name.en
 *
 * Older database files use a flat layout instead: country_code2, country_name,
 * continent_code, continent_name, state_code, state_prov, city, latitude,
 * longitude, zip_code, isp and organization at the top level. Both are read.
 *
 * The top-level "country" object of an ISP database is where the AS is
 * registered, not where the IP is, so it is never used for the location.
 */
class RecordMapper
{
    /**
     * Country code the databases use for addresses with no location (bogons).
     */
    public const UNKNOWN_COUNTRY_CODE = 'ZZ';

    /**
     * @param array[] $records Records of one IP, in file order.
     * @return array Location result keyed by the LocationProvider::*_KEY constants.
     *               Empty when no record has location, ISP or organization data.
     */
    public static function toLocation(array $records)
    {
        $result = [];

        $location = self::pickLocation($records);

        if ($location !== null) {
            $countryCode = strtoupper(self::text($location, ['country', 'code2']));

            $result[LocationProvider::COUNTRY_CODE_KEY] = $countryCode;
            $result[LocationProvider::COUNTRY_NAME_KEY] = self::text($location, ['country', 'name', 'en']);
            $result[LocationProvider::CONTINENT_CODE_KEY] = strtoupper(self::text($location, ['country', 'continent', 'code']));
            $result[LocationProvider::CONTINENT_NAME_KEY] = self::text($location, ['country', 'continent', 'name', 'en']);
            $result[LocationProvider::REGION_CODE_KEY] = self::regionCode(self::text($location, ['state', 'code']), $countryCode);
            $result[LocationProvider::REGION_NAME_KEY] = self::text($location, ['state', 'name', 'en']);
            $result[LocationProvider::CITY_NAME_KEY] = self::text($location, ['city', 'name', 'en']);
            $result[LocationProvider::POSTAL_CODE_KEY] = self::text($location, ['zipcode']);

            $latitude = self::text($location, ['coordinates', 'latitude']);
            $longitude = self::text($location, ['coordinates', 'longitude']);

            if (is_numeric($latitude) && is_numeric($longitude)) {
                $result[LocationProvider::LATITUDE_KEY] = (float) $latitude;
                $result[LocationProvider::LONGITUDE_KEY] = (float) $longitude;
            }
        }

        $asOrganization = self::first($records, [['asn', 'organization'], ['as_organization'], ['organization']]);

        $isp = self::first($records, [['isp']]);
        $result[LocationProvider::ISP_KEY] = $isp !== '' ? $isp : $asOrganization;

        $organization = self::first($records, [['company', 'name', 'en']]);
        $result[LocationProvider::ORG_KEY] = $organization !== '' ? $organization : $asOrganization;

        return array_filter($result, function ($value) {
            return $value !== '' && $value !== null;
        });
    }

    /**
     * The "location" object to use: the first one with a city, else the first
     * one with a country. All location fields come from that one object, so
     * fields from different files are never mixed.
     *
     * @param array[] $records
     * @return array|null
     */
    private static function pickLocation(array $records)
    {
        $withCountry = null;

        foreach ($records as $record) {
            $location = self::locationOf($record);

            if ($location === null) {
                continue;
            }

            $countryCode = strtoupper(self::text($location, ['country', 'code2']));

            if ($countryCode === '' || $countryCode === self::UNKNOWN_COUNTRY_CODE) {
                continue;
            }

            if (self::text($location, ['city', 'name', 'en']) !== '') {
                return $location;
            }

            if ($withCountry === null) {
                $withCountry = $location;
            }
        }

        return $withCountry;
    }

    /**
     * The record's "location" object, or the same structure built from the
     * flat layout of older database files.
     *
     * @param array $record
     * @return array|null
     */
    private static function locationOf(array $record)
    {
        if (isset($record['location']) && is_array($record['location'])) {
            return $record['location'];
        }

        if (!array_key_exists('country_code2', $record)) {
            return null;
        }

        $value = function ($key) use ($record) {
            return array_key_exists($key, $record) ? $record[$key] : '';
        };

        $named = function ($key) use ($record) {
            $name = array_key_exists($key, $record) ? $record[$key] : '';

            return is_array($name) ? $name : ['en' => $name];
        };

        return [
            'country' => [
                'code2' => $value('country_code2'),
                'name' => $named('country_name'),
                'continent' => [
                    'code' => $value('continent_code'),
                    'name' => $named('continent_name'),
                ],
            ],
            'state' => [
                'code' => $value('state_code'),
                'name' => $named('state_prov'),
            ],
            'city' => ['name' => $named('city')],
            'coordinates' => [
                'latitude' => $value('latitude'),
                'longitude' => $value('longitude'),
            ],
            'zipcode' => $value('zip_code'),
        ];
    }

    /**
     * Matomo stores the subdivision part of an ISO 3166-2 code ("FL" for "NL-FL").
     *
     * @param string $code
     * @param string $countryCode
     * @return string
     */
    private static function regionCode($code, $countryCode)
    {
        $code = strtoupper($code);
        $prefix = $countryCode . '-';

        if ($countryCode !== '' && strpos($code, $prefix) === 0) {
            $code = substr($code, strlen($prefix));
        }

        return $code;
    }

    /**
     * The first non-empty value of any of the paths, across the records in order.
     *
     * @param array[] $records
     * @param array[] $paths
     * @return string
     */
    private static function first(array $records, array $paths)
    {
        foreach ($records as $record) {
            foreach ($paths as $path) {
                $value = self::text($record, $path);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    /**
     * The trimmed string at a path, or '' when the path is missing or not a scalar.
     *
     * @param array $data
     * @param string[] $path
     * @return string
     */
    private static function text(array $data, array $path)
    {
        $value = $data;

        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return '';
            }

            $value = $value[$key];
        }

        if (!is_scalar($value) || is_bool($value)) {
            return '';
        }

        return trim((string) $value);
    }
}
