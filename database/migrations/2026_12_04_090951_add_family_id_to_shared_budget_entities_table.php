<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('family_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->index(['family_id', 'is_archived']);
        });

        Schema::table('budgets', function (Blueprint $table) {
            $table->foreignId('family_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->index(['family_id', 'is_active', 'month']);
        });

        Schema::table('savings_goals', function (Blueprint $table) {
            $table->foreignId('family_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->index(['family_id', 'is_completed']);
        });
    }

    public function down(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'is_completed']);
            $table->dropConstrainedForeignId('family_id');
        });

        Schema::table('budgets', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'is_active', 'month']);
            $table->dropConstrainedForeignId('family_id');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'is_archived']);
            $table->dropConstrainedForeignId('family_id');
        });
    }
};
