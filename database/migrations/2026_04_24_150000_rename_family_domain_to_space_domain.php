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
        $renamedSpacesTable = Schema::hasTable('families') && ! Schema::hasTable('spaces');
        $renamedSpaceUserTable = Schema::hasTable('family_user') && ! Schema::hasTable('space_user');
        $renamedAccountsColumn = Schema::hasTable('accounts') && Schema::hasColumn('accounts', 'family_id');
        $renamedCategoriesColumn = Schema::hasTable('categories') && Schema::hasColumn('categories', 'family_id');
        $renamedTransactionsColumn = Schema::hasTable('transactions') && Schema::hasColumn('transactions', 'family_id');
        $renamedPivotColumn = (Schema::hasTable('family_user') && Schema::hasColumn('family_user', 'family_id'))
            || (Schema::hasTable('space_user') && Schema::hasColumn('space_user', 'family_id'));

        if ($renamedSpacesTable) {
            Schema::rename('families', 'spaces');
        }

        if ($renamedSpaceUserTable) {
            Schema::rename('family_user', 'space_user');
        }

        if ($renamedAccountsColumn) {
            $this->dropForeignIfExists('accounts', 'accounts_family_id_foreign');
            $this->dropIndexIfExists('accounts', 'accounts_family_id_type_index');

            Schema::table('accounts', function (Blueprint $table) {
                $table->renameColumn('family_id', 'space_id');
            });
        }

        if ($renamedCategoriesColumn) {
            $this->dropForeignIfExists('categories', 'categories_family_id_foreign');
            $this->dropIndexIfExists('categories', 'categories_family_id_type_index');

            Schema::table('categories', function (Blueprint $table) {
                $table->renameColumn('family_id', 'space_id');
            });
        }

        if ($renamedTransactionsColumn) {
            $this->dropForeignIfExists('transactions', 'transactions_family_id_foreign');
            $this->dropIndexIfExists('transactions', 'transactions_family_id_type_happened_at_index');

            Schema::table('transactions', function (Blueprint $table) {
                $table->renameColumn('family_id', 'space_id');
            });
        }

        if ($renamedPivotColumn) {
            $this->dropForeignIfExists('space_user', 'family_user_family_id_foreign');
            $this->dropIndexIfExists('space_user', 'family_user_family_id_user_id_unique');

            Schema::table('space_user', function (Blueprint $table) {
                $table->renameColumn('family_id', 'space_id');
            });
        }

        if ($renamedAccountsColumn) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->foreign('space_id')->references('id')->on('spaces')->cascadeOnDelete();
                $table->index(['space_id', 'type']);
            });
        }

        if ($renamedCategoriesColumn) {
            Schema::table('categories', function (Blueprint $table) {
                $table->foreign('space_id')->references('id')->on('spaces')->cascadeOnDelete();
                $table->index(['space_id', 'type']);
            });
        }

        if ($renamedTransactionsColumn) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->foreign('space_id')->references('id')->on('spaces')->cascadeOnDelete();
                $table->index(['space_id', 'type', 'happened_at']);
            });
        }

        if ($renamedPivotColumn) {
            Schema::table('space_user', function (Blueprint $table) {
                $table->foreign('space_id')->references('id')->on('spaces')->cascadeOnDelete();
                $table->unique(['space_id', 'user_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('space_user') && Schema::hasColumn('space_user', 'space_id')) {
            $this->dropForeignIfExists('space_user', 'space_user_space_id_foreign');
            $this->dropIndexIfExists('space_user', 'space_user_space_id_user_id_unique');

            Schema::table('space_user', function (Blueprint $table) {
                $table->renameColumn('space_id', 'family_id');
            });
        }

        if (Schema::hasTable('transactions') && Schema::hasColumn('transactions', 'space_id')) {
            $this->dropForeignIfExists('transactions', 'transactions_space_id_foreign');
            $this->dropIndexIfExists('transactions', 'transactions_space_id_type_happened_at_index');

            Schema::table('transactions', function (Blueprint $table) {
                $table->renameColumn('space_id', 'family_id');
            });
        }

        if (Schema::hasTable('categories') && Schema::hasColumn('categories', 'space_id')) {
            $this->dropForeignIfExists('categories', 'categories_space_id_foreign');
            $this->dropIndexIfExists('categories', 'categories_space_id_type_index');

            Schema::table('categories', function (Blueprint $table) {
                $table->renameColumn('space_id', 'family_id');
            });
        }

        if (Schema::hasTable('accounts') && Schema::hasColumn('accounts', 'space_id')) {
            $this->dropForeignIfExists('accounts', 'accounts_space_id_foreign');
            $this->dropIndexIfExists('accounts', 'accounts_space_id_type_index');

            Schema::table('accounts', function (Blueprint $table) {
                $table->renameColumn('space_id', 'family_id');
            });
        }

        if (Schema::hasTable('space_user') && ! Schema::hasTable('family_user')) {
            Schema::rename('space_user', 'family_user');
        }

        if (Schema::hasTable('spaces') && ! Schema::hasTable('families')) {
            Schema::rename('spaces', 'families');
        }
    }

    private function dropForeignIfExists(string $table, string $foreignKeyName): void
    {
        $databaseName = DB::getDatabaseName();
        $foreignKeys = collect(DB::select(
            'select constraint_name from information_schema.key_column_usage where table_schema = ? and table_name = ? and referenced_table_name is not null',
            [$databaseName, $table],
        ))->pluck('constraint_name');

        if ($foreignKeys->contains($foreignKeyName)) {
            Schema::table($table, function (Blueprint $blueprint) use ($foreignKeyName) {
                $blueprint->dropForeign($foreignKeyName);
            });
        }
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        $databaseName = DB::getDatabaseName();
        $indexes = collect(DB::select(
            'select index_name from information_schema.statistics where table_schema = ? and table_name = ?',
            [$databaseName, $table],
        ))->pluck('index_name');

        if ($indexes->contains($indexName)) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
                $blueprint->dropIndex($indexName);
            });
        }
    }
};
