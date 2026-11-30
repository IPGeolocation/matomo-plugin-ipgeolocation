<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Updater;

/**
 * A database download link from the customer's IPGeolocation.io dashboard, for
 * example https://database.ipgeolocation.io/v2/download/security-pro/ip-security-v4?apiKey=...
 *
 * The link always points to the latest release of one product, in the version
 * the subscription includes. The plugin never changes the product or version
 * (a key for one version cannot download another), it only asks for the MMDB
 * format.
 */
class DownloadLink
{
    public const HOST = 'database.ipgeolocation.io';
    public const PATH_PREFIX = '/v2/download/';
    public const KEY_PARAMETER = 'apiKey';

    public const ERROR_NOT_A_LINK = 'not_a_link';
    public const ERROR_WRONG_HOST = 'wrong_host';
    public const ERROR_SAMPLE = 'sample';
    public const ERROR_DIFFERENT_KEYS = 'different_keys';

    /**
     * Status endpoint entry of each product, keyed by the link path without the
     * version suffix ("-v3", "-v4"). Paths as listed in the database catalog
     * (database.ipgeolocation.io/advStats/db) and the older paths used by
     * earlier integrations. Products not listed here are still downloaded, once
     * per update cycle, and installed only when the files changed.
     */
    public const STATUS_ENTRIES = [
        'geo-std/ip-country' => ['standardDatabasesLastModified', 'ipToCountryDatabase'],
        'geo-std/ip-location' => ['standardDatabasesLastModified', 'ipToCityDatabase'],
        'geo-std/ip-city' => ['standardDatabasesLastModified', 'ipToCityDatabase'],
        'geo-std/ip-isp' => ['standardDatabasesLastModified', 'ipToIspDatabase'],
        'geo-std/ip-city-isp' => ['standardDatabasesLastModified', 'ipToCityAndIspDatabase'],
        'geo-max/ip-location' => ['advancedDatabasesLastModified', 'ipCityDatabase'],
        'geo-max/ip-city' => ['advancedDatabasesLastModified', 'ipCityDatabase'],
        'geo-max/ip-asn' => ['advancedDatabasesLastModified', 'ipToASNDatabase'],
        'geo-max/ip-asn-ext' => ['advancedDatabasesLastModified', 'ipToASNExtendedDatabase'],
        'geo-max/ip-company' => ['advancedDatabasesLastModified', 'ipToCompanyDatabase'],
        'geo-max/ip-company-asn' => ['advancedDatabasesLastModified', 'ipToCompanyAsnDatabase'],
        'geo-max/ip-abuse' => ['advancedDatabasesLastModified', 'ipToAbuseDatabase'],
        'geo-max/ip-city-company-asn' => ['advancedDatabasesLastModified', 'ipToCityCompanyAsnDatabase'],
        'geo-max/ip-city-company-asn-abuse' => ['advancedDatabasesLastModified', 'ipToCityCompanyAsnAbuseDatabase'],
        'geo-max/ip-city-company-asn-abuse-security' => ['advancedDatabasesLastModified', 'ipToCityCompanyAsnAbuseSecurityDatabase'],
        'security-pro/ip-security' => ['securityDatabasesLastModified', 'ipSecurityDatabase'],
        'security-pro/ip-residential-proxy' => ['securityDatabasesLastModified', 'residentialProxyDatabase'],
        'security-pro/residential-proxy' => ['securityDatabasesLastModified', 'residentialProxyDatabase'],
        'security-pro/ip-hosting' => ['securityDatabasesLastModified', 'ipHostingDatabase'],
        'security-pro/ip-city-security' => ['securityDatabasesLastModified', 'ipCitySecurityDatabase'],
        'security-pro/ip-city-isp-security' => ['securityDatabasesLastModified', 'ipCityIspSecurityDatabase'],
    ];

    /**
     * @var string For example "security-pro/ip-security-v4"
     */
    private $product;

    /**
     * @var array Query parameters of the link except the key, with format=mmdb.
     */
    private $query;

    /**
     * @var string|null
     */
    private $key;

    /**
     * @param string $product
     * @param array $query
     * @param string|null $key
     */
    private function __construct($product, array $query, $key)
    {
        $this->product = $product;
        $this->query = $query;
        $this->key = $key;
    }

    /**
     * @param string $value A link as pasted by the customer, with or without the key.
     * @return DownloadLink
     * @throws \InvalidArgumentException With one of the ERROR_* codes as message.
     */
    public static function parse($value)
    {
        $value = trim((string) $value);
        $parts = parse_url($value);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host']) || empty($parts['path'])) {
            throw new \InvalidArgumentException(self::ERROR_NOT_A_LINK);
        }

        if (
            strtolower($parts['scheme']) !== 'https' || strtolower($parts['host']) !== self::HOST
            || isset($parts['port']) || isset($parts['user'])
            || strpos($parts['path'], self::PATH_PREFIX) !== 0
        ) {
            throw new \InvalidArgumentException(self::ERROR_WRONG_HOST);
        }

        $product = trim(substr($parts['path'], strlen(self::PATH_PREFIX)), '/');

        if (
            $product === '' || !preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $product)
            || preg_match('#(^|/)\.{1,2}(/|$)#', $product)
        ) {
            throw new \InvalidArgumentException(self::ERROR_NOT_A_LINK);
        }

        // sample databases cover only part of the IP addresses: reports built on them would be wrong
        if (preg_match('/-sample$/i', $product)) {
            throw new \InvalidArgumentException(self::ERROR_SAMPLE);
        }

        $query = [];
        parse_str(isset($parts['query']) ? $parts['query'] : '', $query);

        $key = null;

        if (isset($query[self::KEY_PARAMETER]) && is_string($query[self::KEY_PARAMETER]) && trim($query[self::KEY_PARAMETER]) !== '') {
            $key = trim($query[self::KEY_PARAMETER]);
        }

        unset($query[self::KEY_PARAMETER]);
        $query['format'] = 'mmdb';

        return new self($product, $query, $key);
    }

    /**
     * @param string|null $key
     * @return DownloadLink The same link with this key.
     */
    public function withKey($key)
    {
        $key = $key === null ? null : trim((string) $key);

        return new self($this->product, $this->query, $key === '' ? null : $key);
    }

    /**
     * @return string|null The key the link carries. Never show or log it.
     */
    public function getKey()
    {
        return $this->key;
    }

    /**
     * @return string The link to download, with format=mmdb and the key. Never show or log it.
     */
    public function getUrl()
    {
        $query = $this->query;

        if ($this->key !== null) {
            $query = [self::KEY_PARAMETER => $this->key] + $query;
        }

        return 'https://' . self::HOST . self::PATH_PREFIX . $this->product . '?' . http_build_query($query);
    }

    /**
     * @return string The link as stored in the settings: no key, so it is safe to show.
     */
    public function getStoredLink()
    {
        $query = $this->query;
        unset($query['format']);

        return 'https://' . self::HOST . self::PATH_PREFIX . $this->product . (empty($query) ? '' : '?' . http_build_query($query));
    }

    /**
     * @return string For example "security-pro/ip-security-v4"; safe to show.
     */
    public function getProduct()
    {
        return $this->product;
    }

    /**
     * @return string Name of the subfolder the files are installed in, for example "security-pro-ip-security-v4".
     */
    public function getFolderName()
    {
        return str_replace('/', '-', $this->product);
    }

    /**
     * @return string[]|null [section, entry] in the status endpoint, or null for unknown products.
     */
    public function getStatusEntry()
    {
        $base = preg_replace('/-v\d+$/', '', $this->product);

        return isset(self::STATUS_ENTRIES[$base]) ? self::STATUS_ENTRIES[$base] : null;
    }

    /**
     * Hides keys in any text, for example an error message or a server reply
     * that repeats the link: every "apiKey=..." and every literal key given.
     *
     * @param string $text
     * @param string[] $keys Keys in use; hidden wherever they appear, plain or URL-encoded.
     * @return string
     */
    public static function hideKeys($text, array $keys = [])
    {
        $text = preg_replace('/(' . self::KEY_PARAMETER . '=)[^&\s"\'<>]+/i', '$1***', (string) $text);

        foreach ($keys as $key) {
            $key = (string) $key;

            if (strlen($key) < 4) {
                continue;
            }

            $text = str_replace(array_unique([$key, rawurlencode($key), urlencode($key)]), '***', $text);
        }

        return $text;
    }
}
