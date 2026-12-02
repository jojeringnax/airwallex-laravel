<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\Support\PackageMigration;

return new class extends PackageMigration
{
    public function shouldRun(): bool
    {
        // Full installs already receive this column in the historical shared migration.
        return parent::shouldRun() && ! Schema::hasColumn('airwallex_operations', 'retry_release');
    }

    public function up(): void
    {
        Schema::table('airwallex_operations', fn (Blueprint $table) => $table->longText('retry_release')->nullable());
    }

    public function down(): void
    {
        Schema::table('airwallex_operations', fn (Blueprint $table) => $table->dropColumn('retry_release'));
    }
};
