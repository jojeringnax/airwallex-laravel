<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Jojeringnax\AirwallexLaravel\Support\PackageMigration;

return new class extends PackageMigration
{
    public function up(): void
    {
        Schema::table('airwallex_payment_operations', function (Blueprint $table): void {
            $table->text('confirmation_baseline')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('airwallex_payment_operations', function (Blueprint $table): void {
            $table->dropColumn('confirmation_baseline');
        });
    }
};
