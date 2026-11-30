<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation;

use Piwik\Piwik;
use Piwik\Plugins\IPGeolocation\Database\TrafficClassifier;
use Piwik\Plugins\IPGeolocation\Updater\DatabaseUpdater;
use Piwik\Plugins\IPGeolocation\Updater\DownloadLink;
use Piwik\Settings\FieldConfig;
use Piwik\Settings\Plugin\SystemSetting;

/**
 * Administration > System > General settings > IPGeolocation
 */
class SystemSettings extends \Piwik\Settings\Plugin\SystemSettings
{
    public const DEFAULT_FOLDER = 'misc/ipgeolocation';

    /** @var SystemSetting */
    public $databaseKey;

    /** @var SystemSetting */
    public $downloadLinks;

    /** @var SystemSetting */
    public $updateCycle;

    /** @var SystemSetting */
    public $databaseFolder;

    /** @var SystemSetting */
    public $excludedTrafficTypes;

    /** @var SystemSetting */
    public $excludedThreatScore;

    protected function init()
    {
        // a password field, so Matomo masks it on its own pages (settings, Diagnostic > Config file, settings API);
        // defined before the links, so a key taken from a pasted link is not overwritten by this field's own value
        $this->databaseKey = $this->makeSetting('databaseKey', '', FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $field->introduction = Piwik::translate('IPGeolocation_SettingsDatabasesIntroduction');
            $field->title = Piwik::translate('IPGeolocation_SettingDatabaseKeyTitle');
            $field->uiControl = FieldConfig::UI_CONTROL_PASSWORD;
            $field->description = Piwik::translate('IPGeolocation_SettingDatabaseKeyDescription');
            $field->transform = function ($value) {
                return trim((string) $value);
            };
        });

        $this->downloadLinks = $this->makeSetting('downloadLinks', [], FieldConfig::TYPE_ARRAY, function (FieldConfig $field) {
            $field->title = Piwik::translate('IPGeolocation_SettingDownloadLinksTitle');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXTAREA;
            $field->description = Piwik::translate('IPGeolocation_SettingDownloadLinksDescription');
            // links are stored without the key; a key found in a pasted link goes into the key field
            $field->transform = function ($value) {
                $links = SystemSettings::parseLinks($value);
                $keys = SystemSettings::keysOf($links);

                if (count($keys) === 1) {
                    $this->databaseKey->setValue($keys[0]);
                }

                return array_values(array_map(function (DownloadLink $link) {
                    return $link->getStoredLink();
                }, $links));
            };
            $field->validate = function ($value) {
                $links = [];

                foreach (SystemSettings::cleanLines($value) as $line) {
                    try {
                        $links[] = DownloadLink::parse($line);
                    } catch (\InvalidArgumentException $e) {
                        throw new \Exception(Piwik::translate(
                            'IPGeolocation_InvalidDownloadLink_' . $e->getMessage(),
                            [DownloadLink::hideKeys($line)]
                        ));
                    }
                }

                if (count(SystemSettings::keysOf($links)) > 1) {
                    throw new \Exception(Piwik::translate('IPGeolocation_InvalidDownloadLink_' . DownloadLink::ERROR_DIFFERENT_KEYS));
                }
            };
        });

        $this->updateCycle = $this->makeSetting('updateCycle', DatabaseUpdater::CYCLE_WEEKLY, FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $field->title = Piwik::translate('IPGeolocation_SettingUpdateCycleTitle');
            $field->uiControl = FieldConfig::UI_CONTROL_SINGLE_SELECT;
            $field->availableValues = [
                DatabaseUpdater::CYCLE_WEEKLY => Piwik::translate('IPGeolocation_Weekly'),
                DatabaseUpdater::CYCLE_DAILY => Piwik::translate('IPGeolocation_Daily'),
            ];
            $field->description = Piwik::translate('IPGeolocation_SettingUpdateCycleDescription');
        });

        $this->databaseFolder = $this->makeSetting('databaseFolder', self::DEFAULT_FOLDER, FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $field->title = Piwik::translate('IPGeolocation_SettingDatabaseFolderTitle');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->description = Piwik::translate('IPGeolocation_SettingDatabaseFolderDescription');
            $field->transform = function ($value) {
                return trim((string) $value);
            };
            $field->validate = function ($value) {
                $value = trim((string) $value);

                if ($value === '') {
                    return;
                }

                $folder = SystemSettings::toAbsolutePath($value);

                if (file_exists($folder) && !is_dir($folder)) {
                    throw new \Exception(Piwik::translate('IPGeolocation_FolderIsAFile', [$folder]));
                }

                if (!file_exists($folder) && !is_dir(dirname($folder))) {
                    throw new \Exception(Piwik::translate('IPGeolocation_FolderParentMissing', [$folder]));
                }
            };
        });

        $this->excludedTrafficTypes = $this->makeSetting('excludedTrafficTypes', [], FieldConfig::TYPE_ARRAY, function (FieldConfig $field) {
            $field->introduction = Piwik::translate('IPGeolocation_SettingsTrafficIntroduction');
            $field->title = Piwik::translate('IPGeolocation_SettingExcludedTrafficTypesTitle');
            $field->uiControl = FieldConfig::UI_CONTROL_CHECKBOX;
            $field->availableValues = [];

            foreach (TrafficClassifier::EXCLUDABLE_TYPES as $type) {
                $field->availableValues[$type] = Piwik::translate('IPGeolocation_Exclude_' . $type);
            }

            $field->description = Piwik::translate('IPGeolocation_SettingExcludedTrafficTypesDescription');
            $field->transform = function ($value) {
                return array_values(array_filter((array) $value, function ($type) {
                    return $type !== '' && $type !== null;
                }));
            };
            $field->validate = function ($value) {
                foreach ((array) $value as $type) {
                    if ($type === '' || $type === null) {
                        continue;
                    }

                    if (!in_array($type, TrafficClassifier::EXCLUDABLE_TYPES, true)) {
                        throw new \Exception(Piwik::translate('IPGeolocation_InvalidTrafficType', [(string) $type]));
                    }
                }
            };
        });

        $this->excludedThreatScore = $this->makeSetting('excludedThreatScore', '', FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $field->title = Piwik::translate('IPGeolocation_SettingExcludedThreatScoreTitle');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->description = Piwik::translate('IPGeolocation_SettingExcludedThreatScoreDescription');
            $field->transform = function ($value) {
                return trim((string) $value);
            };
            $field->validate = function ($value) {
                $value = trim((string) $value);

                if ($value !== '' && (!ctype_digit($value) || (int) $value < 1 || (int) $value > 100)) {
                    throw new \Exception(Piwik::translate('IPGeolocation_InvalidThreatScore'));
                }
            };
        });
    }

    /**
     * @return DownloadLink[] Valid links with the database key; invalid ones were rejected when saved.
     */
    public function getDownloadLinks()
    {
        $key = $this->getDatabaseKey();
        $links = [];

        foreach (self::parseLinks($this->downloadLinks->getValue()) as $link) {
            // the key field wins; a link stored with its own key (older settings) keeps it otherwise
            $links[] = $key !== null ? $link->withKey($key) : $link;
        }

        return $links;
    }

    /**
     * @return string|null
     */
    public function getDatabaseKey()
    {
        $key = trim((string) $this->databaseKey->getValue());

        return $key === '' ? null : $key;
    }

    /**
     * @param mixed $value Lines of links.
     * @return DownloadLink[] Valid links, one per product, in order.
     */
    public static function parseLinks($value)
    {
        $links = [];

        foreach (self::cleanLines($value) as $line) {
            try {
                $link = DownloadLink::parse($line);
            } catch (\InvalidArgumentException $e) {
                continue;
            }

            if (!isset($links[$link->getProduct()])) {
                $links[$link->getProduct()] = $link;
            }
        }

        return array_values($links);
    }

    /**
     * @param DownloadLink[] $links
     * @return string[] The distinct keys the links carry.
     */
    public static function keysOf(array $links)
    {
        $keys = [];

        foreach ($links as $link) {
            if ($link->getKey() !== null) {
                $keys[$link->getKey()] = true;
            }
        }

        return array_map('strval', array_keys($keys));
    }

    /**
     * @return string DatabaseUpdater::CYCLE_DAILY or CYCLE_WEEKLY
     */
    public function getUpdateCycle()
    {
        return $this->updateCycle->getValue() === DatabaseUpdater::CYCLE_DAILY
            ? DatabaseUpdater::CYCLE_DAILY
            : DatabaseUpdater::CYCLE_WEEKLY;
    }

    /**
     * @return string Absolute path of the database folder.
     */
    public function getDatabaseFolder()
    {
        $folder = trim((string) $this->databaseFolder->getValue());

        return self::toAbsolutePath($folder === '' ? self::DEFAULT_FOLDER : $folder);
    }

    /**
     * @return string[] Values of TrafficClassifier::EXCLUDABLE_TYPES
     */
    public function getExcludedTrafficTypes()
    {
        return array_values(array_intersect((array) $this->excludedTrafficTypes->getValue(), TrafficClassifier::EXCLUDABLE_TYPES));
    }

    /**
     * @return int|null Exclude visits at this threat score or higher; null when not set.
     */
    public function getExcludedThreatScore()
    {
        $value = trim((string) $this->excludedThreatScore->getValue());

        if ($value === '' || !ctype_digit($value) || (int) $value < 1 || (int) $value > 100) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @param mixed $value An array of lines, or a string with one entry per line.
     * @return string[] Trimmed, non-empty, unique lines.
     */
    public static function cleanLines($value)
    {
        $lines = is_array($value) ? $value : preg_split('/\R/', (string) $value);
        $clean = [];

        foreach ($lines as $line) {
            $line = trim((string) $line);

            if ($line !== '' && !in_array($line, $clean, true)) {
                $clean[] = $line;
            }
        }

        return $clean;
    }

    /**
     * Relative paths start in the Matomo folder.
     *
     * @param string $path
     * @return string
     */
    public static function toAbsolutePath($path)
    {
        $isAbsolute = $path !== '' && ($path[0] === '/' || $path[0] === '\\' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path));

        if ($isAbsolute) {
            return rtrim($path, '/\\');
        }

        return rtrim(PIWIK_INCLUDE_PATH, '/\\') . DIRECTORY_SEPARATOR . rtrim($path, '/\\');
    }
}
