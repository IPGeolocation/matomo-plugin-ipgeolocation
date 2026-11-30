<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\IPGeolocation\Updater\DatabaseUpdater;
use Piwik\Plugins\IPGeolocation\Updater\DownloadLink;

/**
 * @group IPGeolocation
 */
class DownloadLinkTest extends TestCase
{
    private const LINK = 'https://database.ipgeolocation.io/v2/download/security-pro/ip-security-v4?apiKey=TESTKEY123';

    public function testParsesALink()
    {
        $link = DownloadLink::parse('  ' . self::LINK . '  ');

        $this->assertSame('security-pro/ip-security-v4', $link->getProduct());
        $this->assertSame('security-pro-ip-security-v4', $link->getFolderName());
        $this->assertSame(['securityDatabasesLastModified', 'ipSecurityDatabase'], $link->getStatusEntry());
        $this->assertSame(
            'https://database.ipgeolocation.io/v2/download/security-pro/ip-security-v4?apiKey=TESTKEY123&format=mmdb',
            $link->getUrl()
        );
        $this->assertSame('TESTKEY123', $link->getKey());
        // what is stored in the settings never contains the key
        $this->assertSame('https://database.ipgeolocation.io/v2/download/security-pro/ip-security-v4', $link->getStoredLink());
    }

    public function testKeyIsOptionalAndCanBeAddedLater()
    {
        $link = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-std/ip-city-isp');

        $this->assertNull($link->getKey());
        $this->assertSame('https://database.ipgeolocation.io/v2/download/geo-std/ip-city-isp?format=mmdb', $link->getUrl());

        $withKey = $link->withKey(' KEY2 ');
        $this->assertSame('KEY2', $withKey->getKey());
        $this->assertSame('https://database.ipgeolocation.io/v2/download/geo-std/ip-city-isp?apiKey=KEY2&format=mmdb', $withKey->getUrl());
        $this->assertNull($link->withKey('')->getKey());
        $this->assertNull(DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-std/ip-city?apiKey=')->getKey());
    }

    public function testKeepsOtherQueryParameters()
    {
        $link = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-std/ip-city?apiKey=K&build=weekly');

        $this->assertSame('https://database.ipgeolocation.io/v2/download/geo-std/ip-city?build=weekly', $link->getStoredLink());
        $this->assertSame('https://database.ipgeolocation.io/v2/download/geo-std/ip-city?apiKey=K&build=weekly&format=mmdb', $link->getUrl());
        $this->assertSame($link->getUrl(), DownloadLink::parse($link->getStoredLink())->withKey('K')->getUrl());
    }

    public function testAlwaysAsksForMmdb()
    {
        $link = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-std/ip-city-isp?format=csv&apiKey=K');

        $this->assertSame('https://database.ipgeolocation.io/v2/download/geo-std/ip-city-isp?apiKey=K&format=mmdb', $link->getUrl());
        $this->assertSame(['standardDatabasesLastModified', 'ipToCityAndIspDatabase'], $link->getStatusEntry());
    }

    public function testVersionsShareTheStatusEntry()
    {
        $v3 = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/security-pro/ip-security-v3?apiKey=K');
        $plain = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-max/ip-city?apiKey=K');
        $unknown = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-max/ip-city-company-asn-security-v4?apiKey=K');

        $this->assertSame(['securityDatabasesLastModified', 'ipSecurityDatabase'], $v3->getStatusEntry());
        $this->assertSame(['advancedDatabasesLastModified', 'ipCityDatabase'], $plain->getStatusEntry());
        $this->assertNull($unknown->getStatusEntry());

        // catalog paths
        $location = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/geo-std/ip-location?apiKey=K');
        $residential = DownloadLink::parse('https://database.ipgeolocation.io/v2/download/security-pro/residential-proxy-v2?apiKey=K');
        $this->assertSame(['standardDatabasesLastModified', 'ipToCityDatabase'], $location->getStatusEntry());
        $this->assertSame(['securityDatabasesLastModified', 'residentialProxyDatabase'], $residential->getStatusEntry());
    }

    /**
     * @dataProvider invalidLinks
     */
    public function testRejectsInvalidLinks($value, $error)
    {
        try {
            DownloadLink::parse($value);
            $this->fail('Accepted: ' . $value);
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($error, $e->getMessage());
        }
    }

    public static function invalidLinks()
    {
        return [
            ['not a link', DownloadLink::ERROR_NOT_A_LINK],
            ['http://database.ipgeolocation.io/v2/download/geo-std/ip-city?apiKey=K', DownloadLink::ERROR_WRONG_HOST],
            ['https://example.com/v2/download/geo-std/ip-city?apiKey=K', DownloadLink::ERROR_WRONG_HOST],
            ['https://database.ipgeolocation.io.example.com/v2/download/geo-std/ip-city?apiKey=K', DownloadLink::ERROR_WRONG_HOST],
            ['https://database.ipgeolocation.io:8443/v2/download/geo-std/ip-city?apiKey=K', DownloadLink::ERROR_WRONG_HOST],
            ['https://database.ipgeolocation.io/v2/status?apiKey=K', DownloadLink::ERROR_WRONG_HOST],
            ['https://database.ipgeolocation.io/v2/download/../status?apiKey=K', DownloadLink::ERROR_NOT_A_LINK],
            ['https://database.ipgeolocation.io/v2/download/security-pro/ip-hosting-sample?format=mmdb', DownloadLink::ERROR_SAMPLE],
            ['https://database.ipgeolocation.io/v2/download/security-pro/ip-hosting-sample?format=mmdb&apiKey=K', DownloadLink::ERROR_SAMPLE],
        ];
    }

    public function testHidesKeys()
    {
        $this->assertSame(
            'failed: https://database.ipgeolocation.io/v2/download/x?apiKey=***&format=mmdb',
            DownloadLink::hideKeys('failed: https://database.ipgeolocation.io/v2/download/x?apiKey=SECRET&format=mmdb')
        );
        $this->assertSame('{"apikey=***"}', DownloadLink::hideKeys('{"apikey=SECRET"}'));
        // a key repeated in another form (JSON, URL-encoded) is hidden when the key is known
        $this->assertSame('{"apiKey":"***","msg":"bad key ***"}', DownloadLink::hideKeys('{"apiKey":"SECRETVALUE","msg":"bad key SECRETVALUE"}', ['SECRETVALUE']));
        $this->assertSame('x=***', DownloadLink::hideKeys('x=a%2Bb%2Fc%3D', ['a+b/c=']));
        $this->assertSame('short K stays', DownloadLink::hideKeys('short K stays', ['K']));
    }

    public function testParsesChecksums()
    {
        $content = "468d65fd5563b906f9e60c3f0caefb2968f1e5172861be8d6052c66c63b79241  db-ip-security.mmdb\r\n"
            . "26F65D4681214F9F1FBD4E22C0E2D549D5FD3F0FE8E5C991698720FD076EA8D9 *README.md\n"
            . "not a checksum line\n";

        $this->assertSame([
            'db-ip-security.mmdb' => '468d65fd5563b906f9e60c3f0caefb2968f1e5172861be8d6052c66c63b79241',
            'README.md' => '26f65d4681214f9f1fbd4e22c0e2d549d5fd3f0fe8e5c991698720fd076ea8d9',
        ], DatabaseUpdater::parseChecksums($content));
    }

    public function testReleaseTime()
    {
        $status = ['securityDatabasesLastModified' => ['ipSecurityDatabase' => [
            'lastWeeklyUpdate' => '2026-11-30 00:16:43',
            'lastDailyUpdate' => '2026-11-30 00:16:47',
        ]]];
        $link = DownloadLink::parse(self::LINK);

        $this->assertSame('2026-11-30 00:16:43', DatabaseUpdater::releaseTime($status, $link, DatabaseUpdater::CYCLE_WEEKLY));
        $this->assertSame('2026-11-30 00:16:47', DatabaseUpdater::releaseTime($status, $link, DatabaseUpdater::CYCLE_DAILY));
        $this->assertNull(DatabaseUpdater::releaseTime(null, $link, DatabaseUpdater::CYCLE_DAILY));
        $this->assertNull(DatabaseUpdater::releaseTime([], $link, DatabaseUpdater::CYCLE_DAILY));
    }
}
