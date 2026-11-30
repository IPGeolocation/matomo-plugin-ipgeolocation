<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\IPGeolocation\Database\TrafficClassifier;

/**
 * @group IPGeolocation
 */
class TrafficClassifierTest extends TestCase
{
    private const NOW = 1764460800; // 2025-11-30 00:00:00 UTC

    /**
     * An IP Security v4 record with every flag "false".
     */
    private function securityV4(array $flags = [], array $fields = [])
    {
        $record = [
            'is_anonymous' => 'false', 'is_bot' => 'false', 'is_cloud_provider' => 'false',
            'is_corporate_gateway' => 'false', 'is_known_attacker' => 'false', 'is_known_good_bot' => 'false',
            'is_proxy' => 'false', 'is_relay' => 'false', 'is_residential_proxy' => 'false', 'is_spam' => 'false',
            'is_tor' => 'false', 'is_vpn' => 'false', 'proxy_days_seen_7d' => 0, 'proxy_days_seen_30d' => 0,
            'proxy_last_seen' => '', 'threat_score' => 0,
        ];

        foreach ($flags as $flag) {
            $record[$flag] = 'true';
        }

        return array_merge($record, $fields);
    }

    private function typeOf(array $security, array $residential = [], array $hosting = [], array $location = [])
    {
        return TrafficClassifier::classify($security, $residential, $hosting, $location, self::NOW)['type'];
    }

    public function testSingleFlags()
    {
        $this->assertSame('tor', $this->typeOf([$this->securityV4(['is_tor', 'is_anonymous'])]));
        $this->assertSame('bot', $this->typeOf([$this->securityV4(['is_bot'])]));
        $this->assertSame('bot', $this->typeOf([$this->securityV4(['is_known_good_bot'])]));
        $this->assertSame('known_attacker', $this->typeOf([$this->securityV4(['is_known_attacker'])]));
        $this->assertSame('residential_proxy', $this->typeOf([$this->securityV4(['is_residential_proxy', 'is_proxy'])]));
        $this->assertSame('proxy', $this->typeOf([$this->securityV4(['is_proxy'])]));
        $this->assertSame('vpn', $this->typeOf([$this->securityV4(['is_vpn'])]));
        $this->assertSame('relay', $this->typeOf([$this->securityV4(['is_relay'])]));
        $this->assertSame('corporate_gateway', $this->typeOf([$this->securityV4(['is_corporate_gateway'])]));
        $this->assertSame('hosting', $this->typeOf([$this->securityV4(['is_cloud_provider'])]));
        $this->assertSame('not_flagged', $this->typeOf([$this->securityV4(['is_spam'])]));
        $this->assertSame('not_flagged', $this->typeOf([]));
    }

    public function testOrderWhenSeveralFlagsAreSet()
    {
        $this->assertSame('bot', $this->typeOf([$this->securityV4(['is_bot', 'is_tor', 'is_known_attacker'])]));
        $this->assertSame('tor', $this->typeOf([$this->securityV4(['is_tor', 'is_known_attacker', 'is_residential_proxy', 'is_cloud_provider'])]));
        $this->assertSame('known_attacker', $this->typeOf([$this->securityV4(['is_known_attacker', 'is_residential_proxy'])]));
        // a VPN that is also listed as a proxy or a cloud provider is a VPN
        $this->assertSame('vpn', $this->typeOf([$this->securityV4(['is_vpn', 'is_proxy'])]));
        $this->assertSame('vpn', $this->typeOf([$this->securityV4(['is_vpn', 'is_cloud_provider'])]));
        $this->assertSame('corporate_gateway', $this->typeOf([$this->securityV4(['is_corporate_gateway', 'is_cloud_provider'])]));
        $this->assertSame('relay', $this->typeOf([$this->securityV4(['is_relay', 'is_cloud_provider'])]));
    }

    public function testOlderSecurityLayout()
    {
        $v1 = ['is_anonymous' => 'true', 'is_bot' => 'false', 'is_cloud_provider' => 'false', 'is_known_attacker' => 'false',
            'is_proxy' => 'true', 'is_spam' => 'false', 'is_tor' => 'false', 'proxy_type' => 'VPN', 'threat_score' => 45];

        $this->assertSame('vpn', $this->typeOf([$v1]));
        $this->assertSame('vpn', $this->typeOf([array_merge($v1, ['proxy_type' => 'openvpn'])]));
        $this->assertSame('proxy', $this->typeOf([array_merge($v1, ['proxy_type' => 'PROXY'])]));
        $this->assertSame('not_flagged', $this->typeOf([array_merge($v1, ['is_proxy' => 'false', 'proxy_type' => ''])]));
    }

    public function testResidentialProxyDatabase()
    {
        $v2 = ['last_seen' => '2025-11-29', 'proxy_days_seen_7d' => 2, 'proxy_providers' => ['ExampleProxy']];
        $v1 = ['last_seen' => '2025-09-12', 'proxy_provider' => 'ExampleProxy'];

        $this->assertSame('residential_proxy', $this->typeOf([], [$v2]));
        $this->assertSame('residential_proxy', $this->typeOf([], [$v1]));
        // a VPN flag from IP Security does not beat a residential proxy record
        $this->assertSame('residential_proxy', $this->typeOf([$this->securityV4(['is_vpn'])], [$v1]));
    }

    public function testHostingSources()
    {
        $this->assertSame('hosting', $this->typeOf([], [], [['hosting_provider' => 'Example Hosting']]));
        $this->assertSame('hosting', $this->typeOf([], [], [], [['company' => ['type' => 'HOSTING']]]));
        $this->assertSame('hosting', $this->typeOf([], [], [], [['asn' => ['type' => 'hosting']]]));
        $this->assertSame('not_flagged', $this->typeOf([], [], [], [['company' => ['type' => 'ISP']]]));
        // a VPN in a data center stays a VPN
        $this->assertSame('vpn', $this->typeOf([$this->securityV4(['is_vpn'])], [], [['hosting_provider' => 'Example Hosting']]));
    }

    public function testThreatScore()
    {
        $result = TrafficClassifier::classify([$this->securityV4([], ['threat_score' => 45])], [], [], [], self::NOW);
        $this->assertSame(45, $result['threat_score']);

        $result = TrafficClassifier::classify([
            $this->securityV4([], ['threat_score' => 20]),
            $this->securityV4([], ['threat_score' => '85']),
        ], [], [], [], self::NOW);
        $this->assertSame(85, $result['threat_score']);

        // no IP Security record: unknown, not 0
        $result = TrafficClassifier::classify([], [], [['hosting_provider' => 'Example Hosting']], [], self::NOW);
        $this->assertNull($result['threat_score']);

        $result = TrafficClassifier::classify([$this->securityV4([], ['threat_score' => 'n/a'])], [], [], [], self::NOW);
        $this->assertNull($result['threat_score']);
    }

    public function testActiveResidentialProxy()
    {
        $classify = function (array $security, array $residential = []) {
            return TrafficClassifier::classify($security, $residential, [], [], self::NOW)['active_residential_proxy'];
        };

        $this->assertTrue($classify([$this->securityV4(['is_residential_proxy'], ['proxy_days_seen_7d' => 1])]));
        $this->assertFalse($classify([$this->securityV4(['is_residential_proxy'], ['proxy_days_seen_7d' => 0, 'proxy_last_seen' => '2025-11-29'])]));
        // v3 has no day counts: the last-seen date decides
        $v3 = $this->securityV4(['is_residential_proxy']);
        unset($v3['proxy_days_seen_7d'], $v3['proxy_days_seen_30d']);
        $this->assertTrue($classify([array_merge($v3, ['proxy_last_seen' => '2025-11-25'])]));
        $this->assertFalse($classify([array_merge($v3, ['proxy_last_seen' => '2025-10-30'])]));
        $this->assertFalse($classify([array_merge($v3, ['proxy_last_seen' => ''])]));

        $this->assertTrue($classify([], [['last_seen' => '2025-11-20', 'proxy_days_seen_7d' => 3]]));
        $this->assertFalse($classify([], [['last_seen' => '2025-11-20', 'proxy_days_seen_7d' => 0]]));
        $this->assertTrue($classify([], [['last_seen' => '2025-11-28', 'proxy_provider' => 'ExampleProxy']]));
        $this->assertFalse($classify([], [['last_seen' => '2025-09-12', 'proxy_provider' => 'ExampleProxy']]));
    }

    public function testExclusionReason()
    {
        $visit = function ($type, $score = null, $active = false) {
            return ['type' => $type, 'threat_score' => $score, 'active_residential_proxy' => $active];
        };

        $this->assertSame('tor', TrafficClassifier::exclusionReason($visit('tor'), ['tor'], null));
        $this->assertNull(TrafficClassifier::exclusionReason($visit('tor'), ['bot'], null));
        $this->assertSame('residential_proxy', TrafficClassifier::exclusionReason($visit('residential_proxy', 45, true), ['residential_proxy'], null));
        $this->assertNull(TrafficClassifier::exclusionReason($visit('residential_proxy', 45, false), ['residential_proxy'], null));
        // VPN, relay and corporate gateway can never be excluded by type
        $this->assertNull(TrafficClassifier::exclusionReason($visit('vpn', 45), ['vpn', 'relay'], null));
        $this->assertSame('threat_score', TrafficClassifier::exclusionReason($visit('vpn', 85), [], 80));
        $this->assertNull(TrafficClassifier::exclusionReason($visit('vpn', 79), [], 80));
        $this->assertNull(TrafficClassifier::exclusionReason($visit('hosting', null), [], 1));
    }

    public function testStoredNumbersAreStable()
    {
        $this->assertSame([
            'not_flagged' => 1, 'bot' => 2, 'tor' => 3, 'known_attacker' => 4, 'residential_proxy' => 5,
            'proxy' => 6, 'vpn' => 7, 'relay' => 8, 'corporate_gateway' => 9, 'hosting' => 10,
        ], TrafficClassifier::TYPE_IDS);
        $this->assertCount(count(TrafficClassifier::TYPES_IN_ORDER), TrafficClassifier::TYPE_IDS);
    }
}
