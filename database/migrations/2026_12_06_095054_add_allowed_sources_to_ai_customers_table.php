<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IP addresses (or ranges) and domains allowed to use a customer's token.
 * Empty: no restriction.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ai_customers', function (Blueprint $table) {
            $table->json('allowed_sources')->nullable()->after('api_token_issued_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_customers', function (Blueprint $table) {
            $table->dropColumn('allowed_sources');
        });
    }
};
