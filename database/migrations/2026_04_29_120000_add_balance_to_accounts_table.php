<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('accounts', 'balance')) {
                $table->decimal('balance', 12, 2)->default(0)->after('opening_balance');
            }
        });

        DB::table('accounts')
            ->select(['id', 'sync_source', 'opening_balance', 'sync_meta'])
            ->orderBy('id')
            ->get()
            ->each(function (object $account): void {
                $syncMeta = json_decode($account->sync_meta ?? 'null', true);
                $isMonobank = $account->sync_source === 'monobank';

                $balance = $isMonobank
                    ? round(((int) data_get($syncMeta, 'balance', 0)) / 100, 2)
                    : (float) $account->opening_balance;

                DB::table('accounts')
                    ->where('id', $account->id)
                    ->update([
                        'opening_balance' => $isMonobank ? 0 : $account->opening_balance,
                        'balance' => $balance,
                    ]);
            });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            if (Schema::hasColumn('accounts', 'balance')) {
                $table->dropColumn('balance');
            }
        });
    }
};
