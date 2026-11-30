<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Plugins\IPGeolocation\Columns\TrafficType;
use Piwik\Plugins\Live\VisitorDetailsAbstract;
use Piwik\View;

/**
 * Adds the traffic type and threat score to the visitor log, the visitor
 * profile and the Live API.
 */
class VisitorDetails extends VisitorDetailsAbstract
{
    public function extendVisitorDetails(&$visitor)
    {
        $typeId = isset($this->details['ipgeolocation_traffic_type']) ? $this->details['ipgeolocation_traffic_type'] : null;
        $score = isset($this->details['ipgeolocation_threat_score']) ? $this->details['ipgeolocation_threat_score'] : null;

        $type = $typeId === null || $typeId === '' ? '' : TrafficType::toType($typeId);

        $visitor['ipgeolocationTrafficType'] = $type;
        $visitor['ipgeolocationTrafficTypeName'] = $type === '' ? '' : TrafficType::label($type);
        $visitor['ipgeolocationThreatScore'] = $score === null || $score === '' ? null : (int) $score;
    }

    public function renderVisitorDetails($visitorDetails)
    {
        if (empty($visitorDetails['ipgeolocationTrafficType'])) {
            return [];
        }

        $view = new View('@IPGeolocation/_visitorDetails.twig');
        $view->visitInfo = $visitorDetails;

        return [[25, $view->render()]];
    }
}
