<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Masters shared by every store of an account (a chain keeps one catalogue and
 * one customer list), plus per-store overrides for price and minimum stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Short codes per account: P-0001, CAT-001, C-0001 ... (editable by the user).
        Schema::create('code_sequences', function (Blueprint $table) {
            $table->uuid('account_id');
            $table->string('kind', 20);
            $table->unsignedInteger('next_number')->default(1);
            $table->primary(['account_id', 'kind']);
            $table->foreign('account_id')->references('id')->on('accounts')->cascadeOnDelete();
        });

        // Platform-wide list a shop can switch on (Kg, Gram, Litre ...). Not tenant data.
        Schema::create('system_units', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->string('name_ta', 40)->nullable();
            $table->string('short_name', 12);
            $table->string('code', 12)->unique();
            $table->unsignedTinyInteger('decimals')->default(0);
            $table->unsignedSmallInteger('sort')->default(0);
        });

        Schema::create('units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('system_unit_id')->nullable()->constrained('system_units')->nullOnDelete();
            $table->string('name', 40);
            $table->string('name_ta', 40)->nullable();
            $table->string('short_name', 12);
            $table->string('code', 12);
            $table->unsignedTinyInteger('decimals')->default(0); // 0 = whole numbers (Pcs), 3 = kg to the gram
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['account_id', 'code']);
            $table->unique(['account_id', 'system_unit_id']);
            $table->unique(['account_id', 'id']);
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->string('name_ta', 80)->nullable();
            $table->string('description', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['account_id', 'code']);
            $table->unique(['account_id', 'id']);
            $table->foreign(['account_id', 'parent_id'])->references(['account_id', 'id'])->on('categories')->nullOnDelete();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['account_id', 'code']);
            $table->unique(['account_id', 'id']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 120);
            $table->string('name_ta', 120)->nullable();
            $table->uuid('category_id')->nullable();
            $table->uuid('brand_id')->nullable();
            $table->uuid('unit_id');
            $table->uuid('secondary_unit_id')->nullable();
            $table->decimal('secondary_unit_factor', 12, 4)->nullable(); // 1 secondary unit = N base units (1 Box = 12 Pcs)
            $table->decimal('purchase_price', 12, 2)->default(0);
            $table->decimal('selling_price', 12, 2)->default(0);
            $table->decimal('mrp', 12, 2)->nullable();
            $table->decimal('gst_rate', 5, 2)->default(0); // 0, 0.25, 3, 5, 12, 18, 28
            $table->boolean('price_includes_tax')->default(true); // retail prices in India are usually tax-inclusive
            $table->string('hsn', 8)->nullable();
            $table->string('barcode', 32)->nullable();
            $table->boolean('track_stock')->default(true);
            $table->boolean('allow_negative_stock')->default(false);
            $table->decimal('min_stock', 14, 3)->default(0);
            $table->boolean('is_highlighted')->default(false); // shown as a tile on the quick billing screen
            $table->string('image_path')->nullable();
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['account_id', 'code']);
            $table->unique(['account_id', 'id']);
            $table->index(['account_id', 'barcode']);
            $table->index(['account_id', 'is_active', 'name']);
            $table->foreign(['account_id', 'category_id'])->references(['account_id', 'id'])->on('categories')->nullOnDelete();
            $table->foreign(['account_id', 'brand_id'])->references(['account_id', 'id'])->on('brands')->nullOnDelete();
            $table->foreign(['account_id', 'unit_id'])->references(['account_id', 'id'])->on('units')->restrictOnDelete();
            $table->foreign(['account_id', 'secondary_unit_id'])->references(['account_id', 'id'])->on('units')->nullOnDelete();
        });

        // A store can sell at its own price and keep its own minimum stock.
        Schema::create('store_products', function (Blueprint $table) {
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('product_id');
            $table->decimal('selling_price', 12, 2)->nullable();
            $table->decimal('mrp', 12, 2)->nullable();
            $table->decimal('min_stock', 14, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->primary(['store_id', 'product_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->cascadeOnDelete();
        });

        // Every price change, for audit and "why did this price change?".
        Schema::create('price_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->uuid('store_id')->nullable(); // null = the shared catalogue price
            $table->uuid('product_id');
            $table->string('field', 20); // selling_price | purchase_price | mrp
            $table->decimal('old_value', 12, 2)->nullable();
            $table->decimal('new_value', 12, 2)->nullable();
            $table->string('source', 20); // form | bulk_edit | import
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['account_id', 'product_id', 'created_at']);
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->cascadeOnDelete();
        });

        foreach (['customers', 'suppliers'] as $partyTable) {
            Schema::create($partyTable, function (Blueprint $table) use ($partyTable) {
                $table->uuid('id')->primary();
                $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
                $table->string('code', 20);
                $table->string('name', 120);
                $table->string('phone', 15)->nullable();
                $table->string('email')->nullable();
                $table->string('address', 255)->nullable();
                $table->string('city', 60)->nullable();
                $table->string('state', 60)->nullable();
                $table->string('state_code', 2)->nullable();
                $table->string('pincode', 6)->nullable();
                $table->string('gstin', 15)->nullable();
                if ($partyTable === 'customers') {
                    $table->decimal('credit_limit', 12, 2)->default(0); // 0 = no credit allowed
                }
                // Positive: they owe us (customers) / we owe them (suppliers).
                $table->decimal('opening_balance', 12, 2)->default(0);
                $table->string('notes', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
                $table->unique(['account_id', 'code']);
                $table->unique(['account_id', 'id']);
                $table->index(['account_id', 'phone']);
            });
        }

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('kind', 20); // cash | upi | card | bank | wallet | other
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['account_id', 'name']);
            $table->unique(['account_id', 'id']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['account_id', 'name']);
            $table->unique(['account_id', 'id']);
        });

        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_kind_check CHECK (kind IN ('cash', 'upi', 'card', 'bank', 'wallet', 'other'))");
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_prices_check CHECK (purchase_price >= 0 AND selling_price >= 0 AND (mrp IS NULL OR mrp >= 0) AND gst_rate >= 0 AND gst_rate <= 40)');

        foreach (['code_sequences', 'units', 'categories', 'brands', 'products', 'price_changes', 'customers', 'suppliers', 'payment_methods', 'expense_categories'] as $tenantTable) {
            Rls::forAccountTable($tenantTable);
        }
        Rls::forStoreTable('store_products');

        // Readable by the app role, but only the owner (migrations) changes it.
        $appRole = config('database.connections.pgsql.username');
        if (is_string($appRole) && preg_match('/^[a-z_][a-z0-9_]*$/', $appRole)) {
            DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON system_units FROM {$appRole}");
        }
    }

    public function down(): void
    {
        foreach (['expense_categories', 'payment_methods', 'suppliers', 'customers', 'price_changes', 'store_products', 'products', 'brands', 'categories', 'units', 'system_units', 'code_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
