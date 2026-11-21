<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table): void {
            $table->id();
            $table->string('sandbox_token', 32)->index();
            $table->foreignId('office_id')
                ->constrained('office_locations')
                ->cascadeOnDelete();
            $table->string('employee_name', 80);
            $table->decimal('submitted_lat', 10, 7);
            $table->decimal('submitted_lng', 10, 7);
            $table->decimal('distance_meters', 10, 2);
            $table->dateTime('server_timestamp')->index();
            $table->string('status', 16)->index(); // VALID | REJECTED
            $table->string('location_label', 80)->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->string('client_reported_time', 64)->nullable();
            $table->integer('clock_skew_seconds')->default(0);
            $table->timestamps();

            $table->index(['sandbox_token', 'server_timestamp']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendances');
    }
};
