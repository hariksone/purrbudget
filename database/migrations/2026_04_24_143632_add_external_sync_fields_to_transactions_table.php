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
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('external_source')->nullable()->after('type');
            $table->string('external_id')->nullable()->after('external_source');
            $table->json('external_payload')->nullable()->after('external_id');

            $table->unique(['external_source', 'external_id'], 'transactions_external_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique('transactions_external_unique');
            $table->dropColumn([
                'external_source',
                'external_id',
                'external_payload',
            ]);
        });
    }
};
