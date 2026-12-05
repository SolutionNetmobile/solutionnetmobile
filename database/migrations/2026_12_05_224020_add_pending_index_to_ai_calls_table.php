<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calls in progress are counted before every call (concurrency limits).
     */
    public function up(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
        });
    }
};
