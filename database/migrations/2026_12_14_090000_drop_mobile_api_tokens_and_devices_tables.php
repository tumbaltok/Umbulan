<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menghapus tabel peninggalan integrasi APK Native & REST API (user_devices & personal_access_tokens)
     * karena aplikasi kini berjalan penuh sebagai Web Progressive Web App (PWA).
     */
    public function up(): void
    {
        Schema::dropIfExists('user_devices');
        Schema::dropIfExists('personal_access_tokens');
    }

    /**
     * Mengembalikan struktur tabel bila migrasi di-rollback.
     */
    public function down(): void
    {
        if (!Schema::hasTable('user_devices')) {
            Schema::create('user_devices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->string('fcm_token')->unique();
                $table->string('device_name')->nullable();
                $table->string('platform', 30)->default('android');
                $table->timestamp('last_active_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'platform'], 'idx_user_devices_user_platform');
            });
        }

        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->text('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamps();
            });
        }
    }
};
