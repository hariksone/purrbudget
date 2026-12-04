<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'has_password')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('has_password')
                ->default(true)
                ->after('password');
        });

        DB::table('users')
            ->where('email', 'like', '%@telegram.purrbudget.local')
            ->update(['has_password' => false]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'has_password')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('has_password');
        });
    }
};
