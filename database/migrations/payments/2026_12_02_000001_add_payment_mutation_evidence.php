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
            $table->longText('mutation_evidence')->nullable();
            $table->unsignedSmallInteger('provider_http_status')->nullable();
            $table->string('provider_error_code', 128)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('airwallex_payment_operations', function (Blueprint $table): void {
            $table->dropColumn(['mutation_evidence', 'provider_http_status', 'provider_error_code']);
        });
    }
};
