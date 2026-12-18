<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // the invoice recalculated with the stored rules: a different total means a price, tax or VAT rule changed
        if (! Schema::hasColumn('meter_invoices', 'calculated_total')) Schema::table('meter_invoices', function (Blueprint $table) {
            $table->decimal('calculated_total', 10, 2)->nullable()->after('total');
            $table->string('check_status', 16)->nullable()->after('calculated_total'); // ok | changed | new_supplier | not_checked
            $table->json('check_notes')->nullable()->after('check_status');
            $table->string('supplier', 32)->nullable()->after('service');
        });
    }

    public function down(): void
    {
        Schema::table('meter_invoices', fn (Blueprint $table) => $table->dropColumn(['calculated_total', 'check_status', 'check_notes', 'supplier']));
    }
};
