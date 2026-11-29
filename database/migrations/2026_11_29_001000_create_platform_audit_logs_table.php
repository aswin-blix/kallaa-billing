<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 (admin panel): a record of every platform-admin action (account created, licence renewed,
 * devices changed, account suspended...). Shops can never read it: the policy only passes for the
 * admin area, which runs as system.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->uuid('account_id')->nullable();
            $table->uuid('store_id')->nullable();
            $table->string('action', 40); // account.created, licence.renewed, ...
            $table->string('summary', 300);
            $table->json('details')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['account_id', 'created_at']);
            $table->index(['store_id', 'created_at']);
            $table->foreign('admin_id')->references('id')->on('users')->nullOnDelete();
        });

        Rls::forPlatformTable('platform_audit_logs');

        // Append-only for the app: nobody can quietly rewrite what an admin did.
        $appRole = config('database.connections.pgsql.username');
        if (is_string($appRole) && preg_match('/^[a-z_][a-z0-9_]*$/', $appRole)) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON platform_audit_logs FROM {$appRole}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_audit_logs');
    }
};
