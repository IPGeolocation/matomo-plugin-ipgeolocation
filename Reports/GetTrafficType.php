<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Reports;

use Piwik\Piwik;
use Piwik\Plugin\Report;
use Piwik\Plugin\ViewDataTable;
use Piwik\Plugins\CoreVisualizations\Visualizations\HtmlTable;
use Piwik\Plugins\IPGeolocation\Columns\TrafficType;
use Piwik\Plugins\IPGeolocation\Database\TrafficClassifier;
use Piwik\Plugins\IPGeolocation\Status;
use Piwik\Report\ReportWidgetFactory;
use Piwik\Widget\WidgetsList;

/**
 * Visitors > Traffic quality > Traffic type
 */
class GetTrafficType extends Report
{
    protected function init()
    {
        $this->categoryId = 'General_Visitors';
        $this->subcategoryId = 'IPGeolocation_TrafficQuality';
        $this->dimension = new TrafficType();
        $this->name = Piwik::translate('IPGeolocation_TrafficType');
        $this->documentation = Piwik::translate('IPGeolocation_TrafficTypeReportDocumentation');
        $this->order = 10;
        $this->constantRowsCount = true;
    }

    /**
     * Opens with all columns, so bounce rate and actions per visit can be
     * compared between traffic types right away.
     *
     * @return string
     */
    public function getDefaultTypeViewDataTable()
    {
        return HtmlTable\AllColumns::ID;
    }

    public function configureWidgets(WidgetsList $widgetsList, ReportWidgetFactory $factory)
    {
        $widgetsList->addWidgetConfig($factory->createWidget()->setName('IPGeolocation_TrafficType'));
    }

    public function configureView(ViewDataTable $view)
    {
        $view->config->addTranslation('label', $this->dimension->getName());
        $view->config->show_search = false;
        $view->config->show_exclude_low_population = false;
        $view->requestConfig->filter_limit = 15;
        // the two proxy types are easy to mix up, so they are explained right below the table
        $view->config->show_footer_message =
            '<strong>' . Status::escape(TrafficType::label(TrafficClassifier::TYPE_RESIDENTIAL_PROXY)) . '</strong>: '
            . Status::escape(Piwik::translate('IPGeolocation_ResidentialProxyExplained')) . '<br/>'
            . '<strong>' . Status::escape(TrafficType::label(TrafficClassifier::TYPE_PROXY)) . '</strong>: '
            . Status::escape(Piwik::translate('IPGeolocation_OtherProxyExplained')) . '<br/>'
            . Status::escape(Piwik::translate('IPGeolocation_TrafficTypeReportFooter'));
    }
}
