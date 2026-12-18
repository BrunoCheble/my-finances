<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // payment deadline (direct debit day): the next bill is expected the same number of days after its period
        if (! Schema::hasColumn('meter_invoices', 'due_on')) Schema::table('meter_invoices', function (Blueprint $table) {
            $table->date('due_on')->nullable()->after('total');
        });
    }

    public function down(): void
    {
        Schema::table('meter_invoices', fn (Blueprint $table) => $table->dropColumn('due_on'));
    }
};
