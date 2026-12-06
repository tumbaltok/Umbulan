<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Membuat tabel security_events untuk telemetri SIEM & orkestrasi respons SOAR.
     */
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 100)->index();
            $table->string('severity', 20)->default('info')->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target_type')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('ip_address', 45)->nullable()->index();
            $table->text('user_agent')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('path', 255)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('request_id', 64)->nullable()->index();
            $table->string('summary', 500);
            $table->json('context')->nullable();
            $table->string('soar_action', 100)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['severity', 'created_at']);
            $table->index(['event_type', 'created_at']);
        });
    }

    /**
     * Rollback tabel security_events.
     */
    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};
