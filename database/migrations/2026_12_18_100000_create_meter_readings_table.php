<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // a reading of the electricity, gas or water meter of the house;
        // an "invoice" reading closes a supplier invoice and is the start point of the next estimate
        if (! Schema::hasTable('meter_readings')) Schema::create('meter_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('service', 16);
            $table->dateTime('read_at'); // when the reading was taken (date and time)
            $table->decimal('value', 12, 3);
            $table->json('registers')->nullable();
            $table->boolean('invoice')->default(false);
            $table->timestamps();
            $table->index(['user_id', 'service', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meter_readings');
    }
};
