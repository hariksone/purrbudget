<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'report_send_time')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('report_send_time', 5)
                ->default('09:00')
                ->after('report_frequency');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'report_send_time')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('report_send_time');
        });
    }
};
