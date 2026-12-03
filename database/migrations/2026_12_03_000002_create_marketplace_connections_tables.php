<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marketplace connections owned by this app (not n8n): the platform app's
 * own credentials (Shopee partner_id / partner_key, per test / live
 * environment) and one row per authorised shop with its access / refresh
 * tokens, kept fresh by `marketplace:refresh-tokens`. Secrets are stored
 * encrypted (Laravel `encrypted` cast). Runs alongside n8n's shopee_tokens
 * until ShopeeClient is switched over.
 *
 * Permission marketplace_connections.list_ / manage_ goes to the roles that
 * can already see the Channels page — one row at a time, not
 * permissions:sync (it deletes per-attribute grants).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_apps', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 30);          // shopee (lazada / tiktok later)
            $table->string('environment', 10);       // test | live
            $table->string('partner_id', 50);
            $table->text('partner_key');             // encrypted
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['platform', 'environment']);
        });

        Schema::create('marketplace_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_app_id')->constrained('marketplace_apps')->cascadeOnDelete();
            $table->string('platform', 30);
            $table->string('shop_id', 50);
            $table->string('shop_name')->nullable();
            $table->string('region', 10)->nullable();
            $table->text('access_token');            // encrypted
            $table->text('refresh_token');           // encrypted
            $table->timestamp('access_token_expires_at')->nullable();
            $table->timestamp('refresh_token_expires_at')->nullable();
            // the seller's authorisation itself (Shopee: 365 days) — re-authorise before this
            $table->timestamp('authorization_expires_at')->nullable();
            $table->string('status', 20)->default('active'); // active | refresh_failed | expired
            $table->timestamp('last_refreshed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('expiry_notified_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['marketplace_app_id', 'shop_id']);
            $table->index('access_token_expires_at');
        });

        $roleIds = DB::table('role_permissions')
            ->where('granted', true)
            ->where('resource', 'channels')
            ->where('action', 'list_channels')
            ->pluck('role_id')
            ->unique();

        foreach ($roleIds as $roleId) {
            foreach (['list_marketplace_connections', 'manage_marketplace_connections'] as $action) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'resource' => 'marketplace_connections', 'action' => $action],
                    ['granted' => true],
                );
            }
        }

        // User::getAllPermissions() is cached forever per permissions_version
        try {
            foreach (DB::table('users')->get(['id', 'permissions_version']) as $user) {
                Cache::forget("user:{$user->id}:permissions:v{$user->permissions_version}");
            }
        } catch (\Throwable) {
            // cache down — the new grants show once it is cleared next time
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_tokens');
        Schema::dropIfExists('marketplace_apps');
        DB::table('role_permissions')->where('resource', 'marketplace_connections')->delete();
    }
};
