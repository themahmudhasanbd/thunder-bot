<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Sandbox defaults seeded when the keys are missing (zero paid plan
     * needed — the public sandbox test key comes from UddoktaPay's docs).
     */
    public const SEEDS = [
        'uddoktapay_enabled' => true,
        'uddoktapay_sandbox' => true,
        'uddoktapay_base_url' => 'https://sandbox.uddoktapay.com',
        'uddoktapay_api_key' => '982d381360a69d419689740d9f2e26ce36fb7a50',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'uddoktapay_invoice_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('uddoktapay_invoice_id')->nullable()->index();
            });
        }

        foreach (self::SEEDS as $key => $value) {
            if (! DB::table('platform_settings')->where('key', $key)->exists()) {
                DB::table('platform_settings')->insert([
                    'id' => (string) Str::uuid(),
                    'key' => $key,
                    'value' => json_encode($value),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'uddoktapay_invoice_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('uddoktapay_invoice_id');
            });
        }

        // Only remove seed rows this migration created (value untouched).
        $rows = DB::table('platform_settings')
            ->whereIn('key', array_keys(self::SEEDS))
            ->get(['key', 'value']);

        foreach ($rows as $row) {
            if (json_decode($row->value, true) === self::SEEDS[$row->key]) {
                DB::table('platform_settings')->where('key', $row->key)->delete();
            }
        }
    }
};
