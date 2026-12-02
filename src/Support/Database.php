<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Jojeringnax\AirwallexLaravel\Exception\ConfigurationException;
use Jojeringnax\AirwallexLaravel\Exception\OpenTransactionException;

/** @internal Connection shared by the package journals, projections and delivery state. */
final class Database
{
    public static function name(): ?string
    {
        $name = config('airwallex.database.connection');

        if ($name !== null && (! is_string($name) || $name === '')) {
            throw new ConfigurationException('Airwallex database connection must be a configured connection name or null.');
        }

        return $name;
    }

    public static function connection(): Connection
    {
        return DB::connection(self::name());
    }

    public static function assertOutsideTransaction(): void
    {
        $connection = self::connection();
        if ($connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction()) {
            throw new OpenTransactionException('Airwallex mutations require a connection without an open transaction.');
        }
    }
}
