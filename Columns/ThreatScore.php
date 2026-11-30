<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Columns;

use Piwik\Plugins\IPGeolocation\TrafficQuality;
use Piwik\Plugins\UserCountry\Columns\Base;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visitor;

/**
 * Threat score (0 to 100) of the visit's IP from the IP Security database.
 * Empty when the database has no record for the IP, or no IP Security database
 * was installed: a missing record is not the same as a score of 0.
 */
class ThreatScore extends Base
{
    protected $columnName = 'ipgeolocation_threat_score';
    protected $columnType = 'TINYINT UNSIGNED NULL';
    protected $segmentName = 'ipgeolocationThreatScore';
    protected $category = 'IPGeolocation_TrafficQuality';
    protected $nameSingular = 'IPGeolocation_ThreatScore';
    protected $namePlural = 'IPGeolocation_ThreatScores';
    protected $acceptValues = '0 to 100, for example ipgeolocationThreatScore>=50';
    protected $type = self::TYPE_NUMBER;

    public function onNewVisit(Request $request, Visitor $visitor, $action)
    {
        $userInfo = $this->getUserInfo($request, $visitor);
        $result = TrafficQuality::forIp(isset($userInfo['ip']) ? $userInfo['ip'] : null);

        if ($result === null || $result['threat_score'] === null) {
            return false;
        }

        return (int) $result['threat_score'];
    }

    public function getRequiredVisitFields()
    {
        return ['location_ip'];
    }
}
