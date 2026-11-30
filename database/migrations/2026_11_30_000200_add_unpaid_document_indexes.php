<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The dashboard's "customers owe / we owe suppliers" figures read only unpaid documents. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX sales_unpaid_index ON sales (store_id) WHERE status = 'completed' AND paid_amount < grand_total");
        DB::statement("CREATE INDEX purchases_unpaid_index ON purchases (store_id) WHERE status = 'posted' AND paid_amount < grand_total");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS sales_unpaid_index');
        DB::statement('DROP INDEX IF EXISTS purchases_unpaid_index');
    }
};
