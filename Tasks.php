<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Common;
use Piwik\Log;
use Piwik\Plugins\IPGeolocation\Updater\DatabaseUpdater;
use Piwik\Plugins\IPGeolocation\Updater\StateStore;
use Piwik\Plugins\IPGeolocation\Updater\UpdateException;

class Tasks extends \Piwik\Plugin\Tasks
{
    public function schedule()
    {
        $this->daily('updateDatabases');
    }

    /**
     * Checks once a day for new releases of the databases in the "Download
     * links" setting. Database files can be several GB, so downloads only run
     * from the command line (Matomo's cron job), never inside a web request.
     */
    public function updateDatabases()
    {
        $settings = new SystemSettings();
        $links = $settings->getDownloadLinks();

        if (empty($links)) {
            return;
        }

        $store = new StateStore();

        if (!Common::isPhpCliMode()) {
            // keep the record of a recent command line run (for example the console command in a cron job)
            $lastRun = $store->getLastRun();

            if (empty($lastRun['cli']) || time() - (int) $lastRun['time'] > 2 * 86400) {
                $store->setLastRun(time(), false);
            }

            Log::info('IPGeolocation: database updates skipped, they only run from the command line (cron job).');
            return;
        }

        $store->setLastRun(time(), true);

        try {
            $updater = new DatabaseUpdater($settings->getDatabaseFolder(), $links, $settings->getUpdateCycle());

            foreach ($updater->run() as $product => $state) {
                if ($state['result'] === DatabaseUpdater::RESULT_FAILED) {
                    Log::warning('IPGeolocation: update of %s failed: %s', $product, implode(', ', $state['error']['params']) ?: $state['error']['reason']);
                }
            }
        } catch (UpdateException $e) {
            Log::warning('IPGeolocation: database update did not run: %s', $e->getMessage());
        }
    }
}
