<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // an imported utility invoice (PDF): the readings that closed it are the start point of the next estimate,
        // and its consumption per day estimates the current month while there is no new reading
        if (! Schema::hasTable('meter_invoices')) Schema::create('meter_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('service', 16);
            $table->string('document', 64);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('read_from');
            $table->date('read_on');
            $table->decimal('start_value', 12, 3);
            $table->decimal('end_value', 12, 3);
            $table->json('registers')->nullable();
            $table->decimal('conversion_factor', 12, 6)->nullable();
            $table->decimal('total', 10, 2);
            $table->boolean('estimated')->default(false);
            $table->timestamps();
            $table->unique(['user_id', 'service', 'document']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meter_invoices');
    }
};
