<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Back-office documents with a mark letter (SK10/2627/R100000) need 17 characters once a 3-character
 * prefix reaches six digits. The 16-character limit (GST Rule 46) is for invoices, which have no mark.
 */
return new class extends Migration
{
    private const TABLES = ['receipts', 'expenses', 'stock_adjustments', 'processings', 'stock_transfers'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn ($t) => $t->string('number', 17)->change());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn ($t) => $t->string('number', 16)->change());
        }
    }
};
