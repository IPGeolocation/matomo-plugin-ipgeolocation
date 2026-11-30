<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Commands;

use Piwik\Plugin\ConsoleCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Piwik\Plugins\IPGeolocation\Status;
use Piwik\Plugins\IPGeolocation\SystemSettings;
use Piwik\Plugins\IPGeolocation\Updater\DatabaseUpdater;
use Piwik\Plugins\IPGeolocation\Updater\StateStore;
use Piwik\Plugins\IPGeolocation\Updater\UpdateException;

/**
 * ./console ipgeolocation:update-databases [--force]
 */
class UpdateDatabases extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('ipgeolocation:update-databases');
        $this->setDescription('Downloads new releases of the IPGeolocation.io databases set under General settings > IPGeolocation.');
        $this->addNoValueOption('force', null, 'Download every database now, even when no new release is out.');
    }

    protected function doExecute(): int
    {
        $output = $this->getOutput();
        $settings = new SystemSettings();
        $links = $settings->getDownloadLinks();

        if (empty($links)) {
            $output->writeln('No download links are set under Administration > System > General settings > IPGeolocation.');
            return self::SUCCESS;
        }

        $updater = new DatabaseUpdater($settings->getDatabaseFolder(), $links, $settings->getUpdateCycle());
        (new StateStore())->setLastRun(time(), true);

        try {
            $results = $updater->run((bool) $this->getInput()->getOption('force'));
        } catch (UpdateException $e) {
            $output->writeln('<error>' . OutputFormatter::escape(Status::describeError(['reason' => $e->getReason(), 'params' => $e->getParams()])) . '</error>');
            return self::FAILURE;
        }

        $failed = false;

        foreach ($results as $product => $state) {
            $line = OutputFormatter::escape($product . ': ' . Status::describeResult($state));

            if ($state['result'] === DatabaseUpdater::RESULT_FAILED) {
                $failed = true;
                $output->writeln('<error>' . $line . '</error>');
            } else {
                $output->writeln($line);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
