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
        Schema::create('ai_customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->boolean('is_internal')->default(false);
            $table->boolean('is_active')->default(true);
            $table->decimal('monthly_cap_eur', 10, 2)->default(0);
            $table->decimal('alert_threshold', 3, 2)->default(0.8);
            $table->json('features')->nullable();
            $table->text('tone_charter')->nullable();
            $table->text('allowed_facts')->nullable();
            $table->char('api_token_hash', 64)->nullable()->unique();
            $table->string('api_token_hint', 20)->nullable();
            $table->timestamp('api_token_issued_at')->nullable();
            $table->string('anthropic_profile_id', 80)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_customers');
    }
};
