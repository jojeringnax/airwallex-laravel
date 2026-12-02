<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Jojeringnax\AirwallexLaravel\Exception\ConfigurationException;

/** @internal Keep package schema changes and the Laravel migration ledger on the same connection. */
abstract class PackageMigration extends Migration
{
    public function shouldRun(): bool
    {
        $name = Database::name();

        return $name === null || $name === DB::getDefaultConnection();
    }

    public function getConnection(): ?string
    {
        $name = Database::name();
        if ($name !== null && $name !== DB::getDefaultConnection()) {
            throw new ConfigurationException('Run Airwallex migrations with --database set to the configured connection.');
        }

        return parent::getConnection();
    }
}
