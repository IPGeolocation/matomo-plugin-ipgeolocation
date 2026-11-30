<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Archive;
use Piwik\DataTable;
use Piwik\Piwik;
use Piwik\Plugins\IPGeolocation\Columns\TrafficType;
use Piwik\Plugins\IPGeolocation\RecordBuilders\TrafficTypes;

/**
 * Reports of the IPGeolocation.io plugin.
 *
 * @method static \Piwik\Plugins\IPGeolocation\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    /**
     * Visits per traffic type: bot, Tor, known attacker, residential proxy,
     * proxy, VPN, relay, corporate gateway, hosting, not flagged. Visits recorded
     * without an IP Security, Residential Proxy or IP Hosting database are shown
     * as "Not checked".
     *
     * @param int $idSite
     * @param string $period
     * @param string $date
     * @param bool|string $segment
     * @return DataTable|DataTable\Map
     */
    public function getTrafficType($idSite, $period, $date, $segment = false)
    {
        Piwik::checkUserHasViewAccess($idSite);

        $archive = Archive::build($idSite, $period, $date, $segment);
        $dataTable = $archive->getDataTable(TrafficTypes::RECORD_NAME);

        // rows are labelled with the stored number; 0 = visits recorded without a traffic database
        $dataTable->filter('AddSegmentValue', [
            function ($label) {
                return TrafficType::toType($label);
            },
        ]);
        $dataTable->filter('ColumnCallbackReplace', [
            'label',
            function ($label) {
                if ($label == DataTable::LABEL_SUMMARY_ROW) {
                    return $label;
                }

                return TrafficType::label($label);
            },
        ]);
        $dataTable->queueFilter('ReplaceColumnNames');
        $dataTable->queueFilter('ReplaceSummaryRowLabel');

        return $dataTable;
    }
}
