<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // the meters (electricity, gas, water) debited in this category: their bill replaces the typed forecast
        if (! Schema::hasColumn('financial_categories', 'meter_services')) {
            Schema::table('financial_categories', function (Blueprint $table) {
                $table->json('meter_services')->nullable()->after('expected_total');
            });
        }
    }

    public function down(): void
    {
        Schema::table('financial_categories', function (Blueprint $table) {
            $table->dropColumn('meter_services');
        });
    }
};
