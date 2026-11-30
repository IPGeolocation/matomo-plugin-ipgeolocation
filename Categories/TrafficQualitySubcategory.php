<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Categories;

use Piwik\Category\Subcategory;
use Piwik\Piwik;

class TrafficQualitySubcategory extends Subcategory
{
    protected $categoryId = 'General_Visitors';
    protected $id = 'IPGeolocation_TrafficQuality';
    protected $order = 46;

    public function getHelp()
    {
        return '<p>' . Piwik::translate('IPGeolocation_TrafficQualityHelp') . '</p>';
    }
}
