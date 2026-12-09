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
        Schema::table('attendances', function (Blueprint $table): void {
            $table->string('gps_source', 24)->default('FALLBACK_DEFAULT')->after('location_label');
            $table->string('photo_source', 24)->default('NONE')->after('gps_source');
            $table->string('encrypted_photo_path', 255)->nullable()->after('photo_source');
            $table->string('encryption_alg', 64)->nullable()->after('encrypted_photo_path');
            $table->string('encryption_iv', 64)->nullable()->after('encryption_alg');
            $table->text('wrapped_key')->nullable()->after('encryption_iv');
            $table->string('photo_sha256', 64)->nullable()->after('wrapped_key');
            $table->unsignedInteger('photo_size_bytes')->default(0)->after('photo_sha256');
            $table->dateTime('photo_expires_at')->nullable()->index()->after('photo_size_bytes');
            $table->dateTime('photo_purged_at')->nullable()->after('photo_expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropIndex(['photo_expires_at']);
            $table->dropColumn([
                'gps_source',
                'photo_source',
                'encrypted_photo_path',
                'encryption_alg',
                'encryption_iv',
                'wrapped_key',
                'photo_sha256',
                'photo_size_bytes',
                'photo_expires_at',
                'photo_purged_at',
            ]);
        });
    }
};
