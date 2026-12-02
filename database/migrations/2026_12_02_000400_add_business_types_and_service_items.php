<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12A: business type and service items.
 *
 *  - accounts.business_type: the answer to "What kind of business is this?". Null until the owner answers;
 *    an unanswered account works as a grocery shop (what Kallaa was built for). See App\Support\Business\BusinessType.
 *  - products.item_type: goods or service. A service never keeps stock, and its tax code is a SAC
 *    (starts with 99) instead of an HSN.
 *  - sale_items.is_service: what the line was when it was sold, for GSTR-1 (services are reported with
 *    unit "NA" and no quantity) and the e-invoice (IsServc). Old lines are filled from their HSN.
 *  - system_units: units for services (hour, visit, job, session) and "numbers".
 */
return new class extends Migration
{
    private const UNITS = [
        ['Numbers', 'எண்கள்', 'nos', 'NOS', 0],
        ['Hour', 'மணி', 'hr', 'HRS', 2],
        ['Visit', 'வருகை', 'visit', 'VISIT', 0],
        ['Job', 'வேலை', 'job', 'JOB', 0],
        ['Session', 'அமர்வு', 'session', 'SESSION', 0],
    ];

    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('business_type', 12)->nullable();
        });
        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_business_type_check CHECK (business_type IS NULL OR business_type IN ('grocery', 'retail', 'wholesale', 'medical', 'services', 'mixed'))");

        Schema::table('products', function (Blueprint $table) {
            $table->string('item_type', 8)->default('goods');
        });
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_item_type_check CHECK (item_type IN ('goods', 'service'))");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_service_no_stock_check CHECK (item_type = 'goods' OR track_stock = false)");

        Schema::table('sale_items', function (Blueprint $table) {
            $table->boolean('is_service')->default(false);
        });
        DB::statement("UPDATE sale_items SET is_service = true WHERE hsn LIKE '99%'");

        $sort = (int) DB::table('system_units')->max('sort');
        foreach (self::UNITS as [$name, $nameTa, $short, $code, $decimals]) {
            if (DB::table('system_units')->where('code', $code)->exists()) {
                continue;
            }
            DB::table('system_units')->insert([
                'name' => $name,
                'name_ta' => $nameTa,
                'short_name' => $short,
                'code' => $code,
                'decimals' => $decimals,
                'sort' => ++$sort,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('system_units')->whereIn('code', array_column(self::UNITS, 3))->delete();

        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('is_service');
        });

        DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_service_no_stock_check');
        DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_item_type_check');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('item_type');
        });

        DB::statement('ALTER TABLE accounts DROP CONSTRAINT IF EXISTS accounts_business_type_check');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
