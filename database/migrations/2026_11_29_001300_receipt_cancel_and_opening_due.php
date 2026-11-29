<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Receipts can be cancelled, and a customer's opening due counts as money owed.
 *
 *  - customers.opening_due: what is still unpaid of the opening balance (they owed you before the
 *    app). Part of due_amount, so credit limits see it; Receive pays it after this store's bills.
 *  - receipts.opening_paid: how much of a receipt went to the opening due (given back on cancel).
 *  - receipts.cancelled_*: a receipt entered by mistake is cancelled, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('opening_due', 14, 2)->default(0);
        });
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_opening_due_check CHECK (opening_due >= 0)');

        Schema::table('receipts', function (Blueprint $table) {
            $table->decimal('opening_paid', 14, 2)->default(0);
            $table->timestampTz('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 200)->nullable();
        });

        // Existing customers: their opening balance (if they owe) is now part of what they owe.
        // Tables force row-level security even for the owner, so this runs as system.
        DB::statement("SELECT set_config('app.bypass', 'on', false)");
        DB::statement('UPDATE customers SET opening_due = greatest(opening_balance, 0), due_amount = due_amount + greatest(opening_balance, 0) WHERE opening_balance > 0');
        DB::statement("SELECT set_config('app.bypass', '', false)");
    }

    public function down(): void
    {
        DB::statement("SELECT set_config('app.bypass', 'on', false)");
        DB::statement('UPDATE customers SET due_amount = greatest(due_amount - opening_due, 0)');
        DB::statement("SELECT set_config('app.bypass', '', false)");

        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn(['opening_paid', 'cancelled_at', 'cancelled_by', 'cancel_reason']);
        });
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_opening_due_check');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('opening_due');
        });
    }
};
