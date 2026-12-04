<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'daily_report_enabled')) {
                $table->boolean('daily_report_enabled')
                    ->default(false)
                    ->after('report_send_time');
            }

            if (! Schema::hasColumn('users', 'daily_report_send_time')) {
                $table->string('daily_report_send_time', 5)
                    ->default('21:00')
                    ->after('daily_report_enabled');
            }

            if (! Schema::hasColumn('users', 'last_daily_report_sent_at')) {
                $table->timestamp('last_daily_report_sent_at')
                    ->nullable()
                    ->after('last_report_sent_at');
            }
        });

        DB::table('users')
            ->where('report_frequency', 'daily')
            ->update([
                'daily_report_enabled' => true,
                'daily_report_send_time' => DB::raw('COALESCE(report_send_time, "21:00")'),
                'report_frequency' => 'none',
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('users', 'daily_report_enabled') ? 'daily_report_enabled' : null,
                Schema::hasColumn('users', 'daily_report_send_time') ? 'daily_report_send_time' : null,
                Schema::hasColumn('users', 'last_daily_report_sent_at') ? 'last_daily_report_sent_at' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
