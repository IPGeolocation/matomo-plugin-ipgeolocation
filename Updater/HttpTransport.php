<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\Updater;

use Piwik\Http;

/**
 * Downloads through Matomo's HTTP client, so Matomo's proxy settings apply.
 */
class HttpTransport
{
    /**
     * Saves the response to a file. Matomo's client does not report the HTTP
     * status for downloads to a file, so the caller checks the file content.
     *
     * @param string $url
     * @param string $destination
     * @param int $timeout Seconds
     * @throws \Exception On network errors, timeouts or an incomplete download.
     */
    public function download($url, $destination, $timeout)
    {
        // the fifth argument is Matomo's internal redirect counter: always start at 0
        $ok = Http::sendHttpRequest($url, $timeout, null, $destination, 0);

        if ($ok === false) {
            throw new \Exception('The download failed.');
        }
    }

    /**
     * @param string $url
     * @param int $timeout Seconds
     * @return array ['status' => int, 'data' => string]
     * @throws \Exception On network errors or timeouts.
     */
    public function get($url, $timeout)
    {
        $response = Http::sendHttpRequest($url, $timeout, null, null, 0, false, false, true);

        if (!is_array($response)) {
            throw new \Exception('No response from ' . $url);
        }

        return [
            'status' => isset($response['status']) ? (int) $response['status'] : 0,
            'data' => isset($response['data']) ? (string) $response['data'] : '',
        ];
    }
}
