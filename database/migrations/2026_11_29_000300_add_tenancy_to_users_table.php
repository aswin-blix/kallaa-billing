<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Null only for platform admins.
            $table->foreignUuid('account_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            // owner: every store in the account; manager / cashier: stores listed in store_user.
            $table->string('role', 20)->default('cashier')->after('name');
            $table->boolean('is_platform_admin')->default(false)->after('role');
            $table->string('username', 40)->nullable()->after('email');
            $table->string('phone', 20)->nullable()->after('username');
            // 4-character counter passcode (hashed). Unique within each store, checked in the app.
            $table->string('passcode')->nullable()->after('password');
            $table->string('locale', 5)->default('en')->after('passcode');
            $table->boolean('is_active')->default(true)->after('locale');

            $table->unique(['account_id', 'username']);
            $table->unique(['account_id', 'id']);
        });

        // Staff without email (cashiers) are allowed.
        DB::statement('ALTER TABLE users ALTER COLUMN email DROP NOT NULL');
        DB::statement('ALTER TABLE users ALTER COLUMN password DROP NOT NULL');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('owner', 'manager', 'cashier'))");
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_account_required CHECK (is_platform_admin OR account_id IS NOT NULL)');

        // Which stores a manager or cashier may work in.
        Schema::create('store_user', function (Blueprint $table) {
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->unsignedBigInteger('user_id');
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['store_id', 'user_id']);
            $table->index(['account_id', 'user_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'user_id'])->references(['account_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Rls::forAccountTable('users');
        Rls::forStoreTable('store_user');
    }

    public function down(): void
    {
        Schema::dropIfExists('store_user');
        Rls::drop('users');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_account_required');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'id']);
            $table->dropUnique(['account_id', 'username']);
            $table->dropConstrainedForeignId('account_id');
            $table->dropColumn(['role', 'is_platform_admin', 'username', 'phone', 'passcode', 'locale', 'is_active']);
        });
    }
};
