<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Support\Database;
use Jojeringnax\AirwallexLaravel\Support\PackageMigration;

return new class extends PackageMigration
{
    public function up(): void
    {
        Schema::table('airwallex_payment_operations', fn (Blueprint $table) => $table->longText('operation_release')->nullable());
    }

    public function down(): void
    {
        if (Database::connection()->table('airwallex_payment_operations')->whereNotNull('operation_release')->exists()) {
            throw new ConflictException('Payments operation releases retain audit evidence required by this migration.');
        }
        Schema::table('airwallex_payment_operations', fn (Blueprint $table) => $table->dropColumn('operation_release'));
    }
};
