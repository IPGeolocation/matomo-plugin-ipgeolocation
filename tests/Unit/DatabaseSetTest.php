<?php

/**
 * IPGeolocation.io plugin for Matomo
 *
 * @link    https://ipgeolocation.io
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\IPGeolocation\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\IPGeolocation\Database\DatabaseSet;

/**
 * Which MaxMind DB reader is used. SplFileInfo stands in for a reader: it takes a path and does
 * not touch the file system.
 *
 * @group IPGeolocation
 */
class DatabaseSetTest extends TestCase
{
    public function testUsesTheFirstReaderClassThatExists()
    {
        $reader = DatabaseSet::openReader('/data/db-ip-security.mmdb', ['Piwik\\Plugins\\IPGeolocation\\tests\\Unit\\NoSuchReader', \SplFileInfo::class]);

        $this->assertInstanceOf(\SplFileInfo::class, $reader);
        $this->assertSame('/data/db-ip-security.mmdb', $reader->getPathname());
    }

    public function testTriesTheMatomoForWordPressNameFirst()
    {
        // Matomo for WordPress ships the reader under its own namespace, Matomo On-Premise under the library's name
        $this->assertSame(['Matomo\\Dependencies\\MaxMind\\Db\\Reader', 'MaxMind\\Db\\Reader'], DatabaseSet::READER_CLASSES);
    }

    public function testClearErrorWhenMatomoIncludesNoReader()
    {
        $this->expectException(\RuntimeException::class);

        DatabaseSet::openReader('/data/db-ip-security.mmdb', ['Piwik\\Plugins\\IPGeolocation\\tests\\Unit\\NoSuchReader']);
    }

    public function testKindOfDatabaseTypes()
    {
        $this->assertSame(DatabaseSet::KIND_LOCATION, DatabaseSet::kindOf('ipgeolocation.io Database'));
        $this->assertSame(DatabaseSet::KIND_SECURITY, DatabaseSet::kindOf('ipgeolocation.io IP-Security Database'));
        $this->assertSame(DatabaseSet::KIND_RESIDENTIAL_PROXY, DatabaseSet::kindOf('ipgeolocation.io Residential Database'));
        $this->assertSame(DatabaseSet::KIND_HOSTING, DatabaseSet::kindOf('ipgeolocation.io IP Hosting Database'));
        $this->assertNull(DatabaseSet::kindOf('GeoLite2-City'));
        $this->assertNull(DatabaseSet::kindOf('DBIP-City-Lite'));
    }
}
