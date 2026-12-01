<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** @internal Database prerequisites for package schema creation. */
final class DatabaseRequirements
{
    public static function supportedMySqlVersion(string $version, bool $paymentsOnly = false): bool
    {
        return stripos($version, 'mariadb') === false
            && preg_match('/^(8\.[04]\.[0-9]+)(?:[-+].*)?$/D', $version, $matches) === 1
            && (version_compare($matches[1], '8.4.11', '>=') || ($paymentsOnly && $matches[1] === '8.0.42'));
    }

    public static function check(bool $paymentsOnly = false): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            if (version_compare(DB::selectOne('select sqlite_version() as version')->version, '3.43.2', '<') || (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
                throw new RuntimeException('Laravel Airwallex requires SQLite >=3.43.2 with foreign keys enabled.');
            }

            return;
        }

        $mySqlVersions = $paymentsOnly ? 'MySQL 8.4.11+ LTS or 8.0.42' : 'MySQL 8.4.11+ LTS';
        if ($driver !== 'mysql') {
            throw new RuntimeException('Laravel Airwallex requires SQLite >=3.43.2 or '.$mySqlVersions.'.');
        }

        $server = DB::selectOne('select version() as version, @@foreign_key_checks as foreign_keys, @@sql_mode as sql_mode, @@innodb_page_size as page_size, @@innodb_default_row_format as row_format');
        if (! self::supportedMySqlVersion($server->version, $paymentsOnly) || (int) $server->page_size !== 16384 || strtolower($server->row_format) !== 'dynamic' || (int) $server->foreign_keys !== 1 || ! preg_match('/(?:^|,)STRICT_(?:TRANS|ALL)_TABLES(?:,|$)/', $server->sql_mode)) {
            throw new RuntimeException('Laravel Airwallex requires '.$mySqlVersions.' with 16KiB pages, DYNAMIC rows, foreign keys and strict SQL mode enabled.');
        }
    }
}
