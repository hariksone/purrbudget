<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'monobank_webhook_token')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('monobank_webhook_token', 64)
                ->nullable()
                ->unique()
                ->after('telegram_linked_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'monobank_webhook_token')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['monobank_webhook_token']);
            $table->dropColumn('monobank_webhook_token');
        });
    }
};
