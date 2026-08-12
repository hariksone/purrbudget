<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('sync_source')->nullable()->after('type');
            $table->string('external_account_id')->nullable()->after('sync_source');
            $table->text('sync_token')->nullable()->after('external_account_id');
            $table->json('sync_meta')->nullable()->after('sync_token');
            $table->timestamp('last_synced_at')->nullable()->after('sync_meta');

            $table->unique(['space_id', 'sync_source', 'external_account_id'], 'accounts_space_sync_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique('accounts_space_sync_unique');
            $table->dropColumn([
                'sync_source',
                'external_account_id',
                'sync_token',
                'sync_meta',
                'last_synced_at',
            ]);
        });
    }
};
