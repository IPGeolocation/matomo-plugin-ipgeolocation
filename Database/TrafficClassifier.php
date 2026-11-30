<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Database;

/**
 * Gives a visit one traffic type and a threat score from the IP Security,
 * Residential Proxy and IP Hosting databases.
 *
 * Record layouts read:
 * - IP Security v4: is_bot, is_known_good_bot, is_tor, is_known_attacker,
 *   is_residential_proxy, is_proxy, is_vpn, is_relay, is_corporate_gateway,
 *   is_cloud_provider, threat_score, proxy_days_seen_7d, proxy_last_seen
 * - IP Security v3: the same without is_known_good_bot, is_corporate_gateway
 *   and the days-seen counts
 * - IP Security v1 and older files: is_proxy with proxy_type ("VPN", "PROXY"),
 *   is_tor, is_bot, is_known_attacker, is_cloud_provider, threat_score
 * - Residential Proxy v2: proxy_providers, last_seen, proxy_days_seen_7d;
 *   v1: proxy_provider, last_seen. Every record is a residential proxy IP.
 * - IP Hosting: hosting_provider. Every record is a hosting IP.
 * - location databases with company or ASN data: company.type / asn.type "HOSTING"
 *
 * The flags are stored as the text "true" or "false" in the files.
 *
 * When an IP has several flags, the first type in TYPES_IN_ORDER wins. Automated
 * and abusive traffic comes first; VPN, relay and corporate gateway users come
 * before hosting, because those services run in data centers but carry people.
 */
class TrafficClassifier
{
    public const TYPE_BOT = 'bot';
    public const TYPE_TOR = 'tor';
    public const TYPE_KNOWN_ATTACKER = 'known_attacker';
    public const TYPE_RESIDENTIAL_PROXY = 'residential_proxy';
    public const TYPE_PROXY = 'proxy';
    public const TYPE_VPN = 'vpn';
    public const TYPE_RELAY = 'relay';
    public const TYPE_CORPORATE_GATEWAY = 'corporate_gateway';
    public const TYPE_HOSTING = 'hosting';
    public const TYPE_NOT_FLAGGED = 'not_flagged';

    public const TYPES_IN_ORDER = [
        self::TYPE_BOT,
        self::TYPE_TOR,
        self::TYPE_KNOWN_ATTACKER,
        self::TYPE_RESIDENTIAL_PROXY,
        self::TYPE_PROXY,
        self::TYPE_VPN,
        self::TYPE_RELAY,
        self::TYPE_CORPORATE_GATEWAY,
        self::TYPE_HOSTING,
        self::TYPE_NOT_FLAGGED,
    ];

    /**
     * Number stored in the visits table for each type. Never change a number:
     * stored visits keep theirs.
     */
    public const TYPE_IDS = [
        self::TYPE_NOT_FLAGGED => 1,
        self::TYPE_BOT => 2,
        self::TYPE_TOR => 3,
        self::TYPE_KNOWN_ATTACKER => 4,
        self::TYPE_RESIDENTIAL_PROXY => 5,
        self::TYPE_PROXY => 6,
        self::TYPE_VPN => 7,
        self::TYPE_RELAY => 8,
        self::TYPE_CORPORATE_GATEWAY => 9,
        self::TYPE_HOSTING => 10,
    ];

    /**
     * Types that can be excluded from tracking. VPN, relay and corporate
     * gateway traffic is mostly people, so it is only labelled.
     */
    public const EXCLUDABLE_TYPES = [
        self::TYPE_BOT,
        self::TYPE_KNOWN_ATTACKER,
        self::TYPE_TOR,
        self::TYPE_RESIDENTIAL_PROXY,
        self::TYPE_PROXY,
        self::TYPE_HOSTING,
    ];

    /**
     * A residential proxy counts as active when it was seen as a proxy within
     * this many days.
     */
    public const ACTIVE_PROXY_DAYS = 7;

    /**
     * @param array[] $securityRecords IP Security records of the IP
     * @param array[] $residentialRecords Residential Proxy records of the IP
     * @param array[] $hostingRecords IP Hosting records of the IP
     * @param array[] $locationRecords Location, ISP, ASN or company records of the IP
     * @param int|null $now Unix time used for "last seen" dates; null for the current time.
     * @return array ['type' => string, 'threat_score' => int|null, 'active_residential_proxy' => bool]
     */
    public static function classify(
        array $securityRecords,
        array $residentialRecords,
        array $hostingRecords,
        array $locationRecords,
        $now = null
    ) {
        $now = $now === null ? time() : (int) $now;
        $found = array_fill_keys(self::TYPES_IN_ORDER, false);
        $threatScore = null;
        $activeResidentialProxy = false;

        foreach ($securityRecords as $record) {
            $proxyType = strtolower(self::text($record, 'proxy_type'));
            $isVpn = self::isTrue($record, 'is_vpn') || (self::isTrue($record, 'is_proxy') && strpos($proxyType, 'vpn') !== false);
            $isResidential = self::isTrue($record, 'is_residential_proxy');

            $found[self::TYPE_BOT] = $found[self::TYPE_BOT] || self::isTrue($record, 'is_bot') || self::isTrue($record, 'is_known_good_bot');
            $found[self::TYPE_TOR] = $found[self::TYPE_TOR] || self::isTrue($record, 'is_tor');
            $found[self::TYPE_KNOWN_ATTACKER] = $found[self::TYPE_KNOWN_ATTACKER] || self::isTrue($record, 'is_known_attacker');
            $found[self::TYPE_RESIDENTIAL_PROXY] = $found[self::TYPE_RESIDENTIAL_PROXY] || $isResidential;
            $found[self::TYPE_PROXY] = $found[self::TYPE_PROXY] || (self::isTrue($record, 'is_proxy') && !$isVpn && !$isResidential);
            $found[self::TYPE_VPN] = $found[self::TYPE_VPN] || $isVpn;
            $found[self::TYPE_RELAY] = $found[self::TYPE_RELAY] || self::isTrue($record, 'is_relay');
            $found[self::TYPE_CORPORATE_GATEWAY] = $found[self::TYPE_CORPORATE_GATEWAY] || self::isTrue($record, 'is_corporate_gateway');
            $found[self::TYPE_HOSTING] = $found[self::TYPE_HOSTING] || self::isTrue($record, 'is_cloud_provider');

            if ($isResidential && self::seenRecently($record, 'proxy_days_seen_7d', 'proxy_last_seen', $now)) {
                $activeResidentialProxy = true;
            }

            if (isset($record['threat_score']) && is_numeric($record['threat_score'])) {
                $score = max(0, min(100, (int) $record['threat_score']));
                $threatScore = $threatScore === null ? $score : max($threatScore, $score);
            }
        }

        foreach ($residentialRecords as $record) {
            $found[self::TYPE_RESIDENTIAL_PROXY] = true;

            if (self::seenRecently($record, 'proxy_days_seen_7d', 'last_seen', $now)) {
                $activeResidentialProxy = true;
            }
        }

        if (!empty($hostingRecords)) {
            $found[self::TYPE_HOSTING] = true;
        }

        foreach ($locationRecords as $record) {
            foreach (['company', 'asn'] as $object) {
                if (
                    isset($record[$object]) && is_array($record[$object])
                    && strtoupper(self::text($record[$object], 'type')) === 'HOSTING'
                ) {
                    $found[self::TYPE_HOSTING] = true;
                }
            }
        }

        $type = self::TYPE_NOT_FLAGGED;

        foreach (self::TYPES_IN_ORDER as $candidate) {
            if ($found[$candidate]) {
                $type = $candidate;
                break;
            }
        }

        return [
            'type' => $type,
            'threat_score' => $threatScore,
            'active_residential_proxy' => $activeResidentialProxy,
        ];
    }

    /**
     * Whether a classified visit matches the exclusion settings.
     *
     * @param array $classification Result of classify().
     * @param string[] $excludedTypes Values of EXCLUDABLE_TYPES.
     * @param int|null $minThreatScore Exclude at this threat score or higher; null for no limit.
     * @return string|null The reason, or null when the visit is kept.
     */
    public static function exclusionReason(array $classification, array $excludedTypes, $minThreatScore)
    {
        $type = $classification['type'];

        if (in_array($type, $excludedTypes, true) && in_array($type, self::EXCLUDABLE_TYPES, true)) {
            if ($type !== self::TYPE_RESIDENTIAL_PROXY || $classification['active_residential_proxy']) {
                return $type;
            }
        }

        if (
            $minThreatScore !== null && $classification['threat_score'] !== null
            && $classification['threat_score'] >= $minThreatScore
        ) {
            return 'threat_score';
        }

        return null;
    }

    /**
     * Seen within ACTIVE_PROXY_DAYS: the 7-day count of newer files, else the
     * "last seen" date (YYYY-MM-DD) of older files.
     *
     * @param array $record
     * @param string $daysSeenKey
     * @param string $lastSeenKey
     * @param int $now
     * @return bool
     */
    private static function seenRecently(array $record, $daysSeenKey, $lastSeenKey, $now)
    {
        if (isset($record[$daysSeenKey]) && is_numeric($record[$daysSeenKey])) {
            return (int) $record[$daysSeenKey] > 0;
        }

        $lastSeen = self::text($record, $lastSeenKey);

        if ($lastSeen === '') {
            return false;
        }

        $time = strtotime(substr($lastSeen, 0, 10) . ' 00:00:00 UTC');

        return $time !== false && $now - $time <= self::ACTIVE_PROXY_DAYS * 86400;
    }

    /**
     * @param array $record
     * @param string $key
     * @return bool
     */
    private static function isTrue(array $record, $key)
    {
        if (!array_key_exists($key, $record)) {
            return false;
        }

        $value = $record[$key];

        return $value === true || (is_string($value) && strtolower(trim($value)) === 'true');
    }

    /**
     * @param array $record
     * @param string $key
     * @return string
     */
    private static function text(array $record, $key)
    {
        if (!array_key_exists($key, $record) || !is_scalar($record[$key]) || is_bool($record[$key])) {
            return '';
        }

        return trim((string) $record[$key]);
    }
}
