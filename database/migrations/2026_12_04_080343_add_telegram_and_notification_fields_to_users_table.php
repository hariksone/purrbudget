<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('telegram_id')->nullable()->unique()->after('base_currency');
            $table->string('telegram_username')->nullable()->after('telegram_id');
            $table->string('telegram_chat_id')->nullable()->index()->after('telegram_username');
            $table->timestamp('telegram_linked_at')->nullable()->after('telegram_chat_id');
            $table->foreignId('telegram_default_account_id')
                ->nullable()
                ->after('telegram_linked_at')
                ->constrained('accounts')
                ->nullOnDelete();
            $table->boolean('email_reports_enabled')->default(false)->after('telegram_default_account_id');
            $table->boolean('telegram_reports_enabled')->default(false)->after('email_reports_enabled');
            $table->string('report_frequency', 20)->default('weekly')->after('telegram_reports_enabled');
            $table->boolean('notify_budget_alerts')->default(true)->after('report_frequency');
            $table->boolean('notify_monobank_failures')->default(true)->after('notify_budget_alerts');
            $table->timestamp('last_report_sent_at')->nullable()->after('notify_monobank_failures');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('telegram_default_account_id');
            $table->dropIndex(['telegram_chat_id']);
            $table->dropUnique(['telegram_id']);
            $table->dropColumn([
                'telegram_id',
                'telegram_username',
                'telegram_chat_id',
                'telegram_linked_at',
                'email_reports_enabled',
                'telegram_reports_enabled',
                'report_frequency',
                'notify_budget_alerts',
                'notify_monobank_failures',
                'last_report_sent_at',
            ]);
        });
    }
};
