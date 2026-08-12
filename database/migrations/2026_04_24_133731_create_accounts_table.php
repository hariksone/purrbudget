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
        if (Schema::hasTable('accounts')) {
            Schema::table('accounts', function (Blueprint $table) {
                if (! Schema::hasColumn('accounts', 'space_id')) {
                    $table->foreignId('space_id')->constrained('spaces')->cascadeOnDelete();
                }

                $databaseName = DB::getDatabaseName();
                $foreignKeys = collect(DB::select(
                    'select constraint_name from information_schema.key_column_usage where table_schema = ? and table_name = ? and referenced_table_name is not null',
                    [$databaseName, 'accounts'],
                ))->pluck('constraint_name');
                $indexes = collect(DB::select(
                    'select index_name from information_schema.statistics where table_schema = ? and table_name = ?',
                    [$databaseName, 'accounts'],
                ))->pluck('index_name');

                if (! $foreignKeys->contains('accounts_space_id_foreign')) {
                    $table->foreign('space_id')->references('id')->on('spaces')->cascadeOnDelete();
                }

                if (! $indexes->contains('accounts_space_id_type_index')) {
                    $table->index(['space_id', 'type']);
                }
            });

            return;
        }

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('space_id')->constrained('spaces')->cascadeOnDelete();
            $table->string('name');
            $table->string('type')->default('cash');
            $table->string('currency', 3)->default('UAH');
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->boolean('is_archived')->default(false);
            $table->timestamps();

            $table->index(['space_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
