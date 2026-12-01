<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Tests;

use Jojeringnax\AirwallexLaravel\Support\DatabaseRequirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DatabaseRequirementsTest extends TestCase
{
    #[DataProvider('serverVersions')]
    public function test_mysql_server_version_uses_numeric_release_and_retains_the_qualified_line(string $version, bool $all, bool $payments): void
    {
        self::assertSame($all, DatabaseRequirements::supportedMySqlVersion($version));
        self::assertSame($payments, DatabaseRequirements::supportedMySqlVersion($version, true));
    }

    public static function serverVersions(): array
    {
        return [
            ['8.4.11', true, true], ['8.4.11-commercial', true, true], ['8.4.11-debug', true, true],
            ['8.4.11-log', true, true], ['8.4.12', true, true], ['8.4.10-commercial', false, false],
            ['8.0.41', false, false], ['8.0.42', false, true], ['8.0.42-log', false, true],
            ['8.0.44', false, false], ['8.0.42-MariaDB', false, false], ['9.0.0', false, false],
            ['10.11.0-MariaDB', false, false], ['8.4.11-MariaDB', false, false], ['unknown', false, false],
        ];
    }
}
