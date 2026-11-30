<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Piwik;
use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;
use Piwik\Plugins\IPGeolocation\Updater\DatabaseUpdater;
use Piwik\Plugins\IPGeolocation\Updater\StateStore;

/**
 * Status texts shared by the Geolocation admin page, the System Check and the
 * console command.
 */
class Status
{
    /**
     * @param array $state A product state from DatabaseUpdater.
     * @return string Plain text.
     */
    public static function describeResult(array $state)
    {
        $result = isset($state['result']) ? $state['result'] : '';
        $built = !empty($state['build_epoch']) ? gmdate('Y-m-d', (int) $state['build_epoch']) : '';

        switch ($result) {
            case DatabaseUpdater::RESULT_UPDATED:
                return Piwik::translate('IPGeolocation_UpdateResultUpdated', [$built]);
            case DatabaseUpdater::RESULT_NO_CHANGE:
            case DatabaseUpdater::RESULT_UP_TO_DATE:
                return Piwik::translate('IPGeolocation_UpdateResultUpToDate', [$built]);
            case DatabaseUpdater::RESULT_FAILED:
                $message = Piwik::translate('IPGeolocation_UpdateResultFailed', [self::describeError(isset($state['error']) ? $state['error'] : [])]);

                if (!empty($state['files'])) {
                    $message .= ' ' . Piwik::translate('IPGeolocation_UpdateKeepsFiles');
                }

                return $message;
            default:
                return Piwik::translate('IPGeolocation_UpdateResultNotRun');
        }
    }

    /**
     * @param array $error ['reason' => string, 'params' => string[]]
     * @return string Plain text.
     */
    public static function describeError(array $error)
    {
        $reason = isset($error['reason']) ? preg_replace('/[^A-Za-z]/', '', (string) $error['reason']) : '';
        $params = isset($error['params']) && is_array($error['params']) ? array_values($error['params']) : [];

        if ($reason === '') {
            return Piwik::translate('General_Unknown');
        }

        return Piwik::translate('IPGeolocation_UpdateError_' . $reason, $params);
    }

    /**
     * A warning for Administration > Diagnostic > System Check, or null.
     *
     * @return string|null HTML
     */
    public static function getUsageWarning(SystemSettings $settings)
    {
        $links = $settings->getDownloadLinks();

        if (empty($links)) {
            return null;
        }

        $store = new StateStore();
        $messages = [];
        $lastRun = $store->getLastRun();

        if (!empty($lastRun) && empty($lastRun['cli'])) {
            $messages[] = Piwik::translate('IPGeolocation_UpdatesNeedCron');
        }

        foreach ($links as $link) {
            $state = $store->get($link->getProduct());

            if (isset($state['result']) && $state['result'] === DatabaseUpdater::RESULT_FAILED) {
                $messages[] = $link->getProduct() . ': ' . self::describeResult($state);
            }
        }

        if (empty($messages)) {
            return null;
        }

        return implode('<br/>', array_map([self::class, 'escape'], $messages));
    }

    /**
     * Status block for the Geolocation admin page.
     *
     * @return string HTML
     */
    public static function renderAdminHtml(DatabaseSet $databases, SystemSettings $settings)
    {
        $html = [];
        $folder = $databases->getFolder();
        $info = $databases->getDatabaseInfo();

        if (empty($info)) {
            $html[] = '<strong>' . self::escape(Piwik::translate('General_Note')) . '</strong>: '
                . self::escape(Piwik::translate('IPGeolocation_NoDatabaseFound', [$folder]));
        } else {
            $lines = [];

            foreach ($info as $path => $database) {
                $line = '<strong>' . self::escape(self::relativePath($path, $folder)) . '</strong>: '
                    . self::escape(Piwik::translate('IPGeolocation_Kind_' . $database['kind']));

                if ($database['build_epoch'] > 0) {
                    $line .= ', ' . self::escape(Piwik::translate('IPGeolocation_BuiltOn', [gmdate('Y-m-d', $database['build_epoch'])]));
                }

                $lines[] = $line;
            }

            $html[] = '<strong>' . self::escape(Piwik::translate('IPGeolocation_DatabasesFound', [$folder])) . '</strong><br/>'
                . implode('<br/>', $lines);
        }

        $ignored = $databases->getIgnoredFiles();

        if (!empty($ignored)) {
            $names = [];

            foreach (array_keys($ignored) as $path) {
                $names[] = self::relativePath($path, $folder);
            }

            $html[] = self::escape(Piwik::translate('IPGeolocation_FilesIgnored', [implode(', ', $names)]));
        }

        $html[] = self::renderTrafficStatus($databases, $settings);
        $html[] = self::renderUpdateStatus($settings);

        return implode('<br/><br/>', array_filter($html));
    }

    /**
     * @return string HTML
     */
    private static function renderTrafficStatus(DatabaseSet $databases, SystemSettings $settings)
    {
        $title = '<strong>' . self::escape(Piwik::translate('IPGeolocation_TrafficQuality')) . '</strong>: ';

        if (!TrafficQuality::hasTrafficDatabases($databases)) {
            return $title . self::escape(Piwik::translate('IPGeolocation_TrafficQualityOff'));
        }

        $sources = [];

        foreach ([DatabaseSet::KIND_SECURITY, DatabaseSet::KIND_RESIDENTIAL_PROXY, DatabaseSet::KIND_HOSTING] as $kind) {
            if ($databases->hasKind($kind)) {
                $sources[] = Piwik::translate('IPGeolocation_Kind_' . $kind);
            }
        }

        $text = Piwik::translate('IPGeolocation_TrafficQualityOn', [implode(', ', $sources)]);
        $excluded = [];

        foreach ($settings->getExcludedTrafficTypes() as $type) {
            $excluded[] = Piwik::translate('IPGeolocation_Exclude_' . $type);
        }

        $minScore = $settings->getExcludedThreatScore();

        if ($minScore !== null) {
            $excluded[] = Piwik::translate('IPGeolocation_ExcludeThreatScoreShort', [$minScore]);
        }

        $text .= ' ' . (empty($excluded)
            ? Piwik::translate('IPGeolocation_NothingExcluded')
            : Piwik::translate('IPGeolocation_Excluding', [implode('; ', $excluded)]));

        return $title . self::escape($text);
    }

    /**
     * @return string HTML
     */
    private static function renderUpdateStatus(SystemSettings $settings)
    {
        $title = '<strong>' . self::escape(Piwik::translate('IPGeolocation_AutomaticUpdates')) . '</strong>: ';
        $links = $settings->getDownloadLinks();

        if (empty($links)) {
            return $title . self::escape(Piwik::translate('IPGeolocation_AutomaticUpdatesOff'));
        }

        $store = new StateStore();
        $lines = [];

        foreach ($links as $link) {
            $state = $store->get($link->getProduct());
            $line = self::escape($link->getProduct()) . ': ' . self::escape(self::describeResult($state));

            if (!empty($state['last_check'])) {
                $line .= ' ' . self::escape(Piwik::translate('IPGeolocation_LastChecked', [gmdate('Y-m-d H:i', (int) $state['last_check']) . ' UTC']));
            }

            $lines[] = $line;
        }

        $text = $title . self::escape(Piwik::translate(
            $settings->getUpdateCycle() === DatabaseUpdater::CYCLE_DAILY ? 'IPGeolocation_UpdatesDaily' : 'IPGeolocation_UpdatesWeekly'
        )) . '<br/>' . implode('<br/>', $lines);

        foreach ($links as $link) {
            if ($link->getKey() === null) {
                $text .= '<br/>' . self::escape(Piwik::translate('IPGeolocation_DatabaseKeyMissing'));
                break;
            }
        }

        $lastRun = $store->getLastRun();

        if (empty($lastRun) || empty($lastRun['cli'])) {
            $text .= '<br/>' . self::escape(Piwik::translate('IPGeolocation_UpdatesNeedCron'));
        }

        return $text;
    }

    /**
     * @param string $path
     * @param string $folder
     * @return string
     */
    private static function relativePath($path, $folder)
    {
        $prefix = rtrim($folder, '/\\') . DIRECTORY_SEPARATOR;

        return strpos($path, $prefix) === 0 ? substr($path, strlen($prefix)) : $path;
    }

    /**
     * @param string $text
     * @return string
     */
    public static function escape($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
