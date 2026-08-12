<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->index(['user_id', 'type']);
            $table->unique(['user_id', 'sync_source', 'external_account_id'], 'accounts_user_sync_unique');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->index(['user_id', 'type']);
            $table->unique(['user_id', 'system_key'], 'categories_user_system_key_unique');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->index(['user_id', 'type', 'happened_at']);
        });

        $fallbackUserId = DB::table('users')->orderBy('id')->value('id');

        DB::table('transactions')
            ->whereNull('user_id')
            ->whereNotNull('created_by')
            ->update(['user_id' => DB::raw('created_by')]);

        DB::table('accounts')
            ->whereNull('user_id')
            ->orderBy('id')
            ->get(['id'])
            ->each(function (object $account) use ($fallbackUserId): void {
                $ownerId = DB::table('transactions')
                    ->where('account_id', $account->id)
                    ->whereNotNull('user_id')
                    ->orderBy('id')
                    ->value('user_id');

                $ownerId ??= DB::table('transactions')
                    ->where('transfer_destination_account_id', $account->id)
                    ->whereNotNull('user_id')
                    ->orderBy('id')
                    ->value('user_id');

                $ownerId ??= $fallbackUserId;

                if ($ownerId !== null) {
                    DB::table('accounts')
                        ->where('id', $account->id)
                        ->update(['user_id' => $ownerId]);
                }
            });

        DB::table('categories')
            ->whereNull('user_id')
            ->orderBy('id')
            ->get(['id'])
            ->each(function (object $category) use ($fallbackUserId): void {
                $ownerId = DB::table('transactions')
                    ->where('category_id', $category->id)
                    ->whereNotNull('user_id')
                    ->orderBy('id')
                    ->value('user_id');

                $ownerId ??= $fallbackUserId;

                if ($ownerId !== null) {
                    DB::table('categories')
                        ->where('id', $category->id)
                        ->update(['user_id' => $ownerId]);
                }
            });

        if ($fallbackUserId !== null) {
            DB::table('transactions')->whereNull('user_id')->update(['user_id' => $fallbackUserId]);
            DB::table('accounts')->whereNull('user_id')->update(['user_id' => $fallbackUserId]);
            DB::table('categories')->whereNull('user_id')->update(['user_id' => $fallbackUserId]);
        }

        if (Schema::hasTable('transactions')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropUnique('transactions_external_unique');
                $table->unique(['user_id', 'external_source', 'external_id'], 'transactions_user_external_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique('transactions_user_external_unique');
            $table->unique(['external_source', 'external_id'], 'transactions_external_unique');
            $table->dropIndex(['user_id', 'type', 'happened_at']);
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique('categories_user_system_key_unique');
            $table->dropIndex(['user_id', 'type']);
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique('accounts_user_sync_unique');
            $table->dropIndex(['user_id', 'type']);
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
