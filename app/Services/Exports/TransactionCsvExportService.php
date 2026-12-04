<?php

namespace App\Services\Exports;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Family\FamilyAccessService;
use App\Services\Transactions\TransactionFilterService;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionCsvExportService
{
    public function __construct(
        private readonly TransactionFilterService $transactionFilterService,
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    /**
     * @param  array{
     *     search?: ?string,
     *     type?: ?string,
     *     account_id?: ?int,
     *     category_id?: ?int,
     *     uncategorized?: bool,
     *     date_from?: ?string,
     *     date_to?: ?string
     * }  $filters
     */
    public function download(User $user, array $filters = []): StreamedResponse
    {
        $timezone = $user->preferredTimezone();

        return response()->streamDownload(function () use ($user, $filters, $timezone): void {
            $stream = fopen('php://output', 'wb');

            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                __('budget.exports.date'),
                __('budget.exports.time'),
                __('budget.exports.type'),
                __('budget.exports.amount'),
                __('budget.exports.currency'),
                __('budget.exports.account'),
                __('budget.exports.destination_account'),
                __('budget.exports.category'),
                __('budget.exports.note'),
            ], ';');

            foreach ($this->transactionsQuery($user, $filters)->lazyById(200) as $transaction) {
                $happenedAt = $transaction->happened_at->copy()->timezone($timezone);

                fputcsv($stream, [
                    $happenedAt->toDateString(),
                    $happenedAt->format('H:i'),
                    __('budget.transaction_types.'.$transaction->type),
                    number_format((float) $transaction->amount, 2, '.', ''),
                    $transaction->account?->currency ?? 'UAH',
                    $this->sanitizeCsvCell($transaction->account?->name),
                    $this->sanitizeCsvCell($transaction->transferDestinationAccount?->name),
                    $this->sanitizeCsvCell($transaction->category?->display_name),
                    $this->sanitizeCsvCell($transaction->note),
                ], ';');
            }

            fclose($stream);
        }, 'purrbudget-transactions-'.now($timezone)->format('Y-m-d_H-i-s').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array{
     *     search?: ?string,
     *     type?: ?string,
     *     account_id?: ?int,
     *     category_id?: ?int,
     *     uncategorized?: bool,
     *     date_from?: ?string,
     *     date_to?: ?string
     * }  $filters
     * @return Builder<Transaction>
     */
    private function transactionsQuery(User $user, array $filters): Builder
    {
        $scope = in_array($filters['scope'] ?? null, ['all', 'mine', 'family'], true)
            ? (string) $filters['scope']
            : 'all';

        $query = $this->familyAccessService
            ->accessibleTransactionsQuery($user, $scope)
            ->with([
                'account:id,name,currency',
                'category:id,name,system_key',
                'transferDestinationAccount:id,name',
            ])
            ->orderBy('transactions.id');

        unset($filters['scope']);

        return $this->transactionFilterService->apply($query, $user, $filters);
    }

    private function sanitizeCsvCell(?string $value): ?string
    {
        if (filled($value) && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'{$value}";
        }

        return $value;
    }
}
