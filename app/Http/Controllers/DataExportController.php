<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Exports\TransactionCsvExportService;
use App\Services\Transactions\TransactionFilterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataExportController extends Controller
{
    public function transactionsCsv(
        Request $request,
        TransactionCsvExportService $transactionCsvExportService,
        TransactionFilterService $transactionFilterService,
    ): StreamedResponse|RedirectResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect('/login');
        }

        $filters = $transactionFilterService->extractFromRequest($request);

        return $transactionCsvExportService->download($user, $filters);
    }
}
