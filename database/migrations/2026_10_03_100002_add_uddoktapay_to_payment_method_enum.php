<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const METHODS = ['bkash', 'nagad', 'rocket', 'cash', 'uddoktapay'];

    public const ORIGINAL_METHODS = ['bkash', 'nagad', 'rocket', 'cash'];

    /**
     * Laravel 11 stores enum() as varchar + CHECK constraint (both pgsql
     * and sqlite), so adding a value means replacing the constraint.
     */
    public function up(): void
    {
        $this->replaceMethodCheck(self::METHODS);
    }

    public function down(): void
    {
        // Never strand data: only shrink the constraint back when no
        // uddoktapay rows exist.
        if (DB::table('subscription_payments')->where('method', 'uddoktapay')->exists()) {
            return;
        }

        $this->replaceMethodCheck(self::ORIGINAL_METHODS);
    }

    protected function replaceMethodCheck(array $methods): void
    {
        $list = "('".implode("', '", $methods)."')";

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE subscription_payments DROP CONSTRAINT IF EXISTS subscription_payments_method_check');
            DB::statement("ALTER TABLE subscription_payments ADD CONSTRAINT subscription_payments_method_check CHECK (method IN {$list})");

            return;
        }

        // sqlite (tests): Laravel rebuilds the table natively for change().
        Schema::table('subscription_payments', function (Blueprint $table) use ($methods) {
            $table->enum('method', $methods)->default('bkash')->change();
        });
    }
};
