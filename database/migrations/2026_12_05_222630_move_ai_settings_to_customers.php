<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The single connection sheet becomes the Netmobile account (two API keys,
 * exchange rate, global cap) and per-customer settings. The site itself
 * becomes the internal customer "Netmobile", which takes over the sheet's
 * cap, models and editorial settings, and the calls already recorded.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ai_connections', function (Blueprint $table) {
            $table->text('clients_api_key')->nullable()->after('api_key');
            $table->decimal('usd_to_eur', 8, 4)->default(0.92)->after('clients_api_key');
            $table->decimal('monthly_cap_eur', 10, 2)->default(0)->after('usd_to_eur');
            $table->decimal('alert_threshold', 3, 2)->default(0.8)->after('monthly_cap_eur');
        });

        Schema::table('ai_calls', function (Blueprint $table) {
            $table->foreignId('ai_customer_id')->nullable()->after('id')->constrained()->restrictOnDelete();
        });

        Schema::table('ai_connection_logs', function (Blueprint $table) {
            $table->foreignId('ai_customer_id')->nullable()->after('user_id')->constrained()->cascadeOnDelete();
            $table->renameColumn('sheet', 'details');
        });

        $connection = DB::table('ai_connections')->orderBy('id')->first();
        $sheet = is_string($connection?->sheet) ? json_decode($connection->sheet, true) : null;
        $now = now();

        $internalId = DB::table('ai_customers')->insertGetId([
            'name' => 'Netmobile (site de l’agence)',
            'is_internal' => true,
            'is_active' => true,
            'monthly_cap_eur' => $sheet['monthly_cap_eur'] ?? 0,
            'alert_threshold' => $sheet['alert_threshold'] ?? 0.8,
            'features' => is_array($sheet['models'] ?? null) ? json_encode($sheet['models']) : null,
            'tone_charter' => $connection->tone_charter ?? null,
            'allowed_facts' => $connection->allowed_facts ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($connection !== null && is_array($sheet)) {
            DB::table('ai_connections')->where('id', $connection->id)->update([
                'usd_to_eur' => $sheet['usd_to_eur'] ?? 0.92,
                'monthly_cap_eur' => $sheet['monthly_cap_eur'] ?? 0,
                'alert_threshold' => $sheet['alert_threshold'] ?? 0.8,
            ]);
        }

        DB::table('ai_calls')->update(['ai_customer_id' => $internalId]);

        Schema::table('ai_calls', function (Blueprint $table) {
            $table->foreignId('ai_customer_id')->nullable(false)->change();
        });

        Schema::table('ai_connections', function (Blueprint $table) {
            $table->dropColumn(['sheet', 'tone_charter', 'allowed_facts']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_connections', function (Blueprint $table) {
            $table->json('sheet')->nullable();
            $table->text('tone_charter')->nullable();
            $table->text('allowed_facts')->nullable();
        });

        $internal = DB::table('ai_customers')->where('is_internal', true)->first();

        if ($internal !== null) {
            DB::table('ai_connections')->update([
                'tone_charter' => $internal->tone_charter,
                'allowed_facts' => $internal->allowed_facts,
            ]);
        }

        Schema::table('ai_connection_logs', function (Blueprint $table) {
            $table->renameColumn('details', 'sheet');
            $table->dropConstrainedForeignId('ai_customer_id');
        });

        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_customer_id');
        });

        Schema::table('ai_connections', function (Blueprint $table) {
            $table->dropColumn(['clients_api_key', 'usd_to_eur', 'monthly_cap_eur', 'alert_threshold']);
        });
    }
};
