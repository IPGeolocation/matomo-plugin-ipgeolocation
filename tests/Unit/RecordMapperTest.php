<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\tests\Unit;

use Piwik\Plugins\IPGeolocation\Database\RecordMapper;

/**
 * Records below follow the layouts of IPGeolocation.io MMDB files
 * (values shortened; the databases themselves are not shipped).
 *
 * @group IPGeolocation
 * @group RecordMapperTest
 * @group Plugins
 */
class RecordMapperTest extends \PHPUnit\Framework\TestCase
{
    private function locationRecord()
    {
        return [
            'location' => [
                'city' => ['name' => ['en' => 'Dronten', 'de' => 'Dronten']],
                'coordinates' => ['latitude' => '52.53468', 'longitude' => '5.72181'],
                'country' => [
                    'code2' => 'NL',
                    'continent' => ['code' => 'EU', 'name' => ['en' => 'Europe']],
                    'name' => ['en' => 'Netherlands'],
                ],
                'state' => ['code' => 'NL-FL', 'name' => ['en' => 'Flevoland']],
                'zipcode' => '8251',
            ],
            'time_zone' => 'Europe/Amsterdam',
        ];
    }

    public function testCurrentLayoutWithAsnAndCompany(): void
    {
        $result = RecordMapper::toLocation([
            $this->locationRecord(),
            ['asn' => ['as_number' => '60404', 'organization' => 'AS Org B.V.']],
            ['company' => ['name' => ['en' => 'Company B.V.'], 'type' => 'HOSTING']],
        ]);

        $this->assertSame([
            'country_code' => 'NL',
            'country_name' => 'Netherlands',
            'continent_code' => 'EU',
            'continent_name' => 'Europe',
            'region_code' => 'FL',
            'region_name' => 'Flevoland',
            'city_name' => 'Dronten',
            'postal_code' => '8251',
            'lat' => 52.53468,
            'long' => 5.72181,
            'isp' => 'AS Org B.V.',
            'org' => 'Company B.V.',
        ], $result);
    }

    public function testIspDatabaseIspWinsOverAsOrganization(): void
    {
        $result = RecordMapper::toLocation([
            ['asn' => '60404', 'as_organization' => 'AS Org B.V.', 'isp' => 'ISP B.V.', 'connection_type' => 'Fiber'],
        ]);

        $this->assertSame(['isp' => 'ISP B.V.', 'org' => 'AS Org B.V.'], $result);
    }

    public function testAsRegistrationCountryIsNotUsedAsLocation(): void
    {
        $result = RecordMapper::toLocation([
            ['as_country' => 'NL', 'country' => ['code2' => 'NL'], 'isp' => 'ISP B.V.'],
        ]);

        $this->assertArrayNotHasKey('country_code', $result);
    }

    public function testFlatLayoutOfOlderFiles(): void
    {
        $result = RecordMapper::toLocation([[
            'country_code2' => 'US',
            'country_name' => ['en' => 'United States'],
            'continent_code' => 'NA',
            'continent_name' => ['en' => 'North America'],
            'state_code' => 'US-CA',
            'state_prov' => ['en' => 'California'],
            'city' => ['en' => 'Mountain View'],
            'latitude' => 37.4224,
            'longitude' => -122.08421,
            'zip_code' => '94043-1351',
            'isp' => 'Google LLC',
            'organization' => 'Google LLC',
        ]]);

        $this->assertSame('US', $result['country_code']);
        $this->assertSame('CA', $result['region_code']);
        $this->assertSame('Mountain View', $result['city_name']);
        $this->assertEqualsWithDelta(37.4224, $result['lat'], 0.0001);
        $this->assertSame('Google LLC', $result['isp']);
        $this->assertSame('Google LLC', $result['org']);
    }

    public function testUnknownCountryZzIsIgnored(): void
    {
        $result = RecordMapper::toLocation([
            ['location' => ['country' => ['code2' => 'ZZ'], 'city' => ['name' => ['en' => '']]]],
        ]);

        $this->assertSame([], $result);
    }

    public function testLocationWithCityWinsAndFieldsAreNotMixed(): void
    {
        $result = RecordMapper::toLocation([
            ['location' => ['country' => ['code2' => 'US'], 'city' => ['name' => ['en' => '']]]],
            ['location' => ['country' => ['code2' => 'CA'], 'city' => ['name' => ['en' => 'Toronto']], 'state' => ['code' => 'CA-ON']]],
        ]);

        $this->assertSame('CA', $result['country_code']);
        $this->assertSame('ON', $result['region_code']);
        $this->assertSame('Toronto', $result['city_name']);
    }

    public function testIncompleteCoordinatesAreDropped(): void
    {
        $result = RecordMapper::toLocation([
            ['location' => ['country' => ['code2' => 'DE'], 'coordinates' => ['latitude' => '', 'longitude' => '13.4']]],
        ]);

        $this->assertArrayNotHasKey('lat', $result);
        $this->assertArrayNotHasKey('long', $result);
    }

    public function testNoRecordsAndMalformedValues(): void
    {
        $this->assertSame([], RecordMapper::toLocation([]));
        $this->assertSame([], RecordMapper::toLocation([['location' => 'x', 'isp' => ['x'], 'company' => 'y']]));
    }
}
