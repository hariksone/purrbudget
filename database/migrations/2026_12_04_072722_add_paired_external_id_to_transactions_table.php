<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('paired_external_id')->nullable()->after('external_id');
            $table->index(['user_id', 'external_source', 'paired_external_id'], 'transactions_user_paired_external_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_user_paired_external_index');
            $table->dropColumn('paired_external_id');
        });
    }
};
