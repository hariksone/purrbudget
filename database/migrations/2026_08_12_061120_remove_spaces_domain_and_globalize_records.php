<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildAccountsTableForSqlite();
            $this->rebuildCategoriesTableForSqlite();
            $this->rebuildTransactionsTableForSqlite();

            Schema::dropIfExists('space_user');
            Schema::dropIfExists('spaces');

            return;
        }

        if (Schema::hasTable('accounts')) {
            $this->dropIndexIfExists('accounts', 'accounts_space_sync_unique');

            if (Schema::hasColumn('accounts', 'space_id')) {
                Schema::table('accounts', function (Blueprint $table) {
                    $table->dropForeign(['space_id']);
                    $table->dropColumn('space_id');
                });
            }
        }

        if (Schema::hasTable('categories')) {
            $this->dropIndexIfExists('categories', 'categories_space_system_key_unique');

            if (Schema::hasColumn('categories', 'space_id')) {
                Schema::table('categories', function (Blueprint $table) {
                    $table->dropForeign(['space_id']);
                    $table->dropColumn('space_id');
                });
            }
        }

        if (Schema::hasTable('transactions')) {
            if (Schema::hasColumn('transactions', 'space_id')) {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->dropForeign(['space_id']);
                    $table->dropColumn('space_id');
                });
            }
        }

        if (Schema::hasTable('space_user')) {
            Schema::drop('space_user');
        }

        if (Schema::hasTable('spaces')) {
            Schema::drop('spaces');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('spaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('currency', 3)->default('UAH');
            $table->string('timezone')->default('Europe/Kiev');
            $table->timestamps();
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('space_id')->nullable()->after('id')->constrained('spaces')->cascadeOnDelete();
            $table->index(['space_id', 'type']);
            $table->unique(['space_id', 'sync_source', 'external_account_id'], 'accounts_space_sync_unique');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('space_id')->nullable()->after('id')->constrained('spaces')->cascadeOnDelete();
            $table->index(['space_id', 'type']);
            $table->unique(['space_id', 'system_key'], 'categories_space_system_key_unique');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('space_id')->nullable()->after('id')->constrained('spaces')->cascadeOnDelete();
            $table->index(['space_id', 'type', 'happened_at']);
        });

        Schema::create('space_user', function (Blueprint $table) {
            $table->foreignId('space_id')->constrained('spaces')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->timestamps();
            $table->unique(['space_id', 'user_id']);
        });

        $spaceId = DB::table('spaces')->insertGetId([
            'owner_id' => DB::table('users')->value('id'),
            'name' => 'Відновлений простір',
            'currency' => 'UAH',
            'timezone' => 'Europe/Kiev',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('accounts')->update(['space_id' => $spaceId]);
        DB::table('categories')->update(['space_id' => $spaceId]);
        DB::table('transactions')->update(['space_id' => $spaceId]);
    }

    private function dropForeignIfExists(string $table, string $foreignKey): void
    {
        $foreignKeys = collect(Schema::getForeignKeys($table))
            ->pluck('name')
            ->filter()
            ->all();

        if (! in_array($foreignKey, $foreignKeys, true)) {
            return;
        }

        Schema::table($table, function (Blueprint $table) use ($foreignKey) {
            $table->dropForeign($foreignKey);
        });
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        $indexes = collect(Schema::getIndexes($table))
            ->pluck('name')
            ->filter()
            ->all();

        if (! in_array($indexName, $indexes, true)) {
            return;
        }

        Schema::table($table, function (Blueprint $table) use ($indexName) {
            $table->dropIndex($indexName);
        });
    }

    private function rebuildAccountsTableForSqlite(): void
    {
        if (! Schema::hasTable('accounts') || ! Schema::hasColumn('accounts', 'space_id')) {
            return;
        }

        Schema::disableForeignKeyConstraints();

        Schema::rename('accounts', 'accounts_old');

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type')->default('cash');
            $table->string('sync_source')->nullable();
            $table->string('external_account_id')->nullable();
            $table->text('sync_token')->nullable();
            $table->json('sync_meta')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('currency', 3)->default('UAH');
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->decimal('credit_limit', 12, 2)->default(0);
            $table->decimal('balance', 12, 2)->default(0);
            $table->boolean('is_archived')->default(false);
            $table->timestamps();
        });

        DB::table('accounts_old')
            ->select([
                'id',
                'name',
                'type',
                'sync_source',
                'external_account_id',
                'sync_token',
                'sync_meta',
                'last_synced_at',
                'currency',
                'opening_balance',
                'credit_limit',
                'balance',
                'is_archived',
                'created_at',
                'updated_at',
            ])
            ->orderBy('id')
            ->get()
            ->each(fn (object $row) => DB::table('accounts')->insert((array) $row));

        Schema::drop('accounts_old');
        Schema::enableForeignKeyConstraints();
    }

    private function rebuildCategoriesTableForSqlite(): void
    {
        if (! Schema::hasTable('categories') || ! Schema::hasColumn('categories', 'space_id')) {
            return;
        }

        Schema::disableForeignKeyConstraints();

        Schema::rename('categories', 'categories_old');

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('system_key')->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('name');
            $table->string('type')->default('expense');
            $table->string('color')->nullable();
            $table->string('icon')->nullable();
            $table->timestamps();
        });

        DB::table('categories_old')
            ->select([
                'id',
                'system_key',
                'parent_id',
                'name',
                'type',
                'color',
                'icon',
                'created_at',
                'updated_at',
            ])
            ->orderBy('id')
            ->get()
            ->each(fn (object $row) => DB::table('categories')->insert((array) $row));

        Schema::drop('categories_old');
        Schema::enableForeignKeyConstraints();
    }

    private function rebuildTransactionsTableForSqlite(): void
    {
        if (! Schema::hasTable('transactions') || ! Schema::hasColumn('transactions', 'space_id')) {
            return;
        }

        Schema::disableForeignKeyConstraints();

        Schema::rename('transactions', 'transactions_old');

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('transfer_destination_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('type')->default('expense');
            $table->string('external_source')->nullable();
            $table->string('external_id')->nullable();
            $table->json('external_payload')->nullable();
            $table->decimal('amount', 12, 2);
            $table->text('note')->nullable();
            $table->timestamp('happened_at');
            $table->timestamps();
        });

        DB::table('transactions_old')
            ->select([
                'id',
                'account_id',
                'category_id',
                'created_by',
                'transfer_destination_account_id',
                'type',
                'external_source',
                'external_id',
                'external_payload',
                'amount',
                'note',
                'happened_at',
                'created_at',
                'updated_at',
            ])
            ->orderBy('id')
            ->get()
            ->each(fn (object $row) => DB::table('transactions')->insert((array) $row));

        Schema::drop('transactions_old');
        DB::statement('create unique index transactions_external_unique on transactions (external_source, external_id)');
        Schema::enableForeignKeyConstraints();
    }
};
