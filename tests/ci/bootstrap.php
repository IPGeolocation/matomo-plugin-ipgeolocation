<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/*
 * Bootstrap for running the plugin's checks without a Matomo installation (CI on Linux and Windows).
 * Inside Matomo, run the tests with Matomo's own command instead: ./console tests:run IPGeolocation
 *
 * Provides small stand-ins for the only Matomo classes the tested code uses: the option table and
 * the location field names. PHPUnit and the MaxMind reader come from tests/ci/vendor (Composer).
 */

namespace Piwik {
    /**
     * In-memory stand-in for Matomo's option table, with the same LIKE matching as MySQL
     * (% any text, _ one character, backslash escapes).
     */
    class Option
    {
        public static $data = [];

        public static function get($name)
        {
            return isset(self::$data[$name]) ? self::$data[$name] : false;
        }

        public static function set($name, $value, $autoload = 0)
        {
            self::$data[$name] = $value;
        }

        public static function delete($name)
        {
            unset(self::$data[$name]);
        }

        public static function getLike($pattern)
        {
            $result = [];

            foreach (self::$data as $name => $value) {
                if (self::matches($pattern, $name)) {
                    $result[$name] = $value;
                }
            }

            return $result;
        }

        public static function deleteLike($pattern)
        {
            foreach (array_keys(self::getLike($pattern)) as $name) {
                unset(self::$data[$name]);
            }
        }

        private static function matches($pattern, $name)
        {
            $regex = '';
            $length = strlen($pattern);

            for ($i = 0; $i < $length; $i++) {
                $char = $pattern[$i];

                if ($char === '\\' && $i + 1 < $length) {
                    $regex .= preg_quote($pattern[++$i], '/');
                } elseif ($char === '%') {
                    $regex .= '.*';
                } elseif ($char === '_') {
                    $regex .= '.';
                } else {
                    $regex .= preg_quote($char, '/');
                }
            }

            return (bool) preg_match('/^' . $regex . '$/s', $name);
        }
    }
}

namespace Piwik\Plugins\UserCountry {
    /**
     * The location field names of Matomo's LocationProvider (the same in Matomo 5 and 6).
     */
    abstract class LocationProvider
    {
        public const CONTINENT_CODE_KEY = 'continent_code';
        public const CONTINENT_NAME_KEY = 'continent_name';
        public const COUNTRY_CODE_KEY = 'country_code';
        public const COUNTRY_NAME_KEY = 'country_name';
        public const REGION_CODE_KEY = 'region_code';
        public const REGION_NAME_KEY = 'region_name';
        public const CITY_NAME_KEY = 'city_name';
        public const AREA_CODE_KEY = 'area_code';
        public const LATITUDE_KEY = 'lat';
        public const LONGITUDE_KEY = 'long';
        public const POSTAL_CODE_KEY = 'postal_code';
        public const ISP_KEY = 'isp';
        public const ORG_KEY = 'org';
    }
}

namespace {
    if (!defined('PIWIK_INCLUDE_PATH')) {
        define('PIWIK_INCLUDE_PATH', sys_get_temp_dir());
    }

    $vendor = __DIR__ . '/vendor/autoload.php';

    if (!is_file($vendor)) {
        fwrite(STDERR, "Run Composer first, see .github/workflows/tests.yml (tests/ci/vendor/autoload.php is missing)\n");
        exit(1);
    }

    require $vendor;

    spl_autoload_register(function ($class) {
        $prefix = 'Piwik\\Plugins\\IPGeolocation\\';

        if (strpos($class, $prefix) !== 0) {
            return;
        }

        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($file)) {
            require $file;
        }
    });
}
