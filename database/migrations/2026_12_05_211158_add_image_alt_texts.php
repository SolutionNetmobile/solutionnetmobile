<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Alternative texts of the images shown on the public site.
     */
    public function up(): void
    {
        Schema::table('prestations', function (Blueprint $table) {
            $table->string('image_alt', 200)->nullable()->after('image');
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->string('image_alt', 200)->nullable()->after('image');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('logo_alt', 200)->nullable()->after('logo');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('prestations', function (Blueprint $table) {
            $table->dropColumn('image_alt');
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->dropColumn('image_alt');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('logo_alt');
        });
    }
};
