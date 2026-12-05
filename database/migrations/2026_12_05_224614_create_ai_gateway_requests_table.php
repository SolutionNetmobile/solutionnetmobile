<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotency of the gateway API: one row per (customer, key). Only the hash
     * of the request is kept; the response of a billed request is kept
     * encrypted for a day so that a retry does not pay twice, then purged.
     */
    public function up(): void
    {
        Schema::create('ai_gateway_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_customer_id')->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->string('feature', 30);
            $table->char('request_hash', 64);
            $table->boolean('is_completed')->default(false);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('response')->nullable();
            $table->foreignId('ai_call_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['ai_customer_id', 'idempotency_key']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_gateway_requests');
    }
};
