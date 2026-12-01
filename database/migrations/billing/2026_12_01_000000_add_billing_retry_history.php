<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        // Full installs already receive this column in the historical shared migration.
        return ! Schema::hasColumn('airwallex_operations', 'retry_release');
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
