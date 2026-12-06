<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Business type of each AI customer (config ai.business_types). The internal
 * customer is the agency itself; the existing gateway customers were all
 * restaurants.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ai_customers', function (Blueprint $table) {
            $table->string('business_type', 40)->nullable()->after('name');
        });

        DB::table('ai_customers')->where('is_internal', true)->update(['business_type' => 'agency']);
        DB::table('ai_customers')->where('is_internal', false)->update(['business_type' => 'restaurant']);

        Schema::table('ai_customers', function (Blueprint $table) {
            $table->string('business_type', 40)->nullable(false)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_customers', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
