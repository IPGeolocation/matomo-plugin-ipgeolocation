<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Columns;

use Piwik\Metrics\Formatter;
use Piwik\Piwik;
use Piwik\Plugins\IPGeolocation\Database\TrafficClassifier;
use Piwik\Plugins\IPGeolocation\TrafficQuality;
use Piwik\Plugins\UserCountry\Columns\Base;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visitor;

/**
 * The traffic type of a visit (bot, Tor, residential proxy, VPN, hosting, ...),
 * stored as a number (TrafficClassifier::TYPE_IDS). Empty when no IP Security,
 * Residential Proxy or IP Hosting database was installed when the visit started.
 *
 * Extends the UserCountry base column so the IP is chosen the same way as for
 * the location: the full IP, or the anonymized IP when Matomo is set to use
 * anonymized IPs for enriching visits.
 */
class TrafficType extends Base
{
    protected $columnName = 'ipgeolocation_traffic_type';
    protected $columnType = 'TINYINT UNSIGNED NULL';
    protected $segmentName = 'ipgeolocationTrafficType';
    protected $category = 'IPGeolocation_TrafficQuality';
    protected $nameSingular = 'IPGeolocation_TrafficType';
    protected $namePlural = 'IPGeolocation_TrafficTypes';
    protected $type = self::TYPE_ENUM;

    public function onNewVisit(Request $request, Visitor $visitor, $action)
    {
        $userInfo = $this->getUserInfo($request, $visitor);
        $result = TrafficQuality::forIp(isset($userInfo['ip']) ? $userInfo['ip'] : null);

        if ($result === null) {
            return false;
        }

        return TrafficClassifier::TYPE_IDS[$result['type']];
    }

    public function getRequiredVisitFields()
    {
        return ['location_ip'];
    }

    /**
     * Stored number => segment value. Matomo builds the segment from this:
     * ipgeolocationTrafficType==vpn matches the stored number 7.
     *
     * @return string[]
     */
    public function getEnumColumnValues()
    {
        return array_flip(TrafficClassifier::TYPE_IDS);
    }

    public function formatValue($value, $idSite, Formatter $formatter)
    {
        return self::label($value);
    }

    /**
     * The type name ("vpn") for a stored number or a type name, or '' when unknown.
     *
     * @param mixed $value
     * @return string
     */
    public static function toType($value)
    {
        $types = array_flip(TrafficClassifier::TYPE_IDS);

        if (is_numeric($value)) {
            return isset($types[(int) $value]) ? $types[(int) $value] : '';
        }

        $value = strtolower(trim((string) $value));

        return isset(TrafficClassifier::TYPE_IDS[$value]) ? $value : '';
    }

    /**
     * The translated label for a stored number or a type name.
     *
     * @param mixed $value
     * @return string
     */
    public static function label($value)
    {
        $type = self::toType($value);

        if ($type === '') {
            return Piwik::translate('IPGeolocation_TrafficTypeNotChecked');
        }

        return Piwik::translate('IPGeolocation_TrafficType_' . $type);
    }
}
