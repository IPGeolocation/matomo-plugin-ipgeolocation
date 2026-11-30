<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Updater;

/**
 * A failed update step. The reason is a short code with parameters, turned
 * into a translated message where it is shown (IPGeolocation_UpdateError_<code>).
 */
class UpdateException extends \Exception
{
    public const FOLDER_NOT_WRITABLE = 'FolderNotWritable';
    public const NO_KEY = 'NoKey';
    public const BUSY = 'Busy';
    public const DOWNLOAD_FAILED = 'DownloadFailed';
    public const NOT_AN_ARCHIVE = 'NotAnArchive';
    public const NO_ZIP_EXTENSION = 'NoZipExtension';
    public const NO_DATABASE_IN_ARCHIVE = 'NoDatabaseInArchive';
    public const NO_CHECKSUM_FILE = 'NoChecksumFile';
    public const NO_CHECKSUM_FOR_FILE = 'NoChecksumForFile';
    public const CHECKSUM_MISMATCH = 'ChecksumMismatch';
    public const NOT_ENOUGH_SPACE = 'NotEnoughSpace';
    public const NOT_AN_IPGEOLOCATION_DATABASE = 'NotAnIPGeolocationDatabase';
    public const CANNOT_INSTALL = 'CannotInstall';

    /**
     * @var string
     */
    private $reason;

    /**
     * @var string[]
     */
    private $params;

    /**
     * @param string $reason One of the constants.
     * @param string[] $params Values for the message; never contain a key.
     */
    public function __construct($reason, array $params = [])
    {
        $this->reason = $reason;
        $this->params = array_map(function ($param) {
            return DownloadLink::hideKeys((string) $param);
        }, $params);

        parent::__construct($reason . (empty($this->params) ? '' : ': ' . implode(', ', $this->params)));
    }

    /**
     * @return string
     */
    public function getReason()
    {
        return $this->reason;
    }

    /**
     * @return string[]
     */
    public function getParams()
    {
        return $this->params;
    }
}
