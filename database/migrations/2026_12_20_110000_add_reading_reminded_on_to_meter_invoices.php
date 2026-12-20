<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // last day the "send the meter reading" push went out for this meter (one per reading window)
        if (! Schema::hasColumn('meter_invoices', 'reading_reminded_on')) {
            Schema::table('meter_invoices', function (Blueprint $table) {
                $table->date('reading_reminded_on')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('meter_invoices', function (Blueprint $table) {
            $table->dropColumn('reading_reminded_on');
        });
    }
};
