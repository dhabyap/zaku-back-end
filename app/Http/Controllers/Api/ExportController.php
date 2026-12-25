<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\DashboardService;
use App\Traits\ApiResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    use ApiResponse;

    /**
     * Generate PDF for monthly recap.
     */
    public function monthlyPdf(Request $request, DashboardService $dashboardService): Response
    {
        $request->validate([
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
        ]);

        $month = $request->query('month', null);
        $year = $request->query('year', null);

        // Default to previous month if no month/year is provided
        if (empty($month) || empty($year)) {
            $prevMonth = now()->subMonthNoOverflow();
            $month = $prevMonth->month;
            $year = $prevMonth->year;
        }

        // Get the same data as the monthlyRecap endpoint
        $data = $dashboardService->getMonthlyRecap($request->user(), (int) $month, (int) $year);

        // Load the PDF view and pass the data
        $pdf = Pdf::loadView('exports.monthly_recap', $data);

        // Set PDF options (optional)
        $pdf->setPaper('a4', 'portrait');

        // Return the PDF as a download
        return $pdf->download("zaku-recap-{$year}-{$month}.pdf");
    }

    /**
     * Export transactions to CSV.
     */
    public function transactionsCsv(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'type' => ['nullable', 'string'],
        ]);
        $type = $filters['type'] ?? null; // income, expense, or all
        $userId = $request->user()->id;

        $query = Transaction::query()
            ->whereHas('wallet', fn ($q) => $q->where('user_id', $userId))
            ->with('category')
            ->orderByDesc('transaction_date')
            ->orderByDesc('id');

        if (! empty($filters['start_date'])) {
            $query->whereDate('transaction_date', '>=', $filters['start_date']);
        }
        if (! empty($filters['end_date'])) {
            $query->whereDate('transaction_date', '<=', $filters['end_date']);
        }
        if (in_array($type, [Transaction::TYPE_INCOME, Transaction::TYPE_EXPENSE], true)) {
            $query->where('type', $type);
        }

        $filename = 'zaku-transactions-' . date('Y-m-d') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($query) {
            $handle = fopen('php://output', 'w');
            // Add UTF-8 BOM for Excel compatibility
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // CSV Header
            fputcsv($handle, ['ID', 'Tanggal', 'Tipe', 'Kategori', 'Jumlah (IDR)', 'Deskripsi', 'Sumber'], ',', '"', '');

            $query->chunk(500, function ($transactions) use ($handle) {
                foreach ($transactions as $tx) {
                    fputcsv($handle, [
                        $tx->id,
                        $tx->transaction_date?->format('Y-m-d') ?? '',
                        $tx->type === 'income' ? 'Pemasukan' : 'Pengeluaran',
                        $tx->category ? $tx->category->name : 'Tanpa Kategori',
                        (int) $tx->amount,
                        $this->csvText($tx->description),
                        $tx->source ?? 'manual',
                    ], ',', '"', '');
                }
            });

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    /** Stop spreadsheet apps from running a description as a formula. */
    private function csvText(?string $text): string
    {
        $text = (string) $text;

        return preg_match('/^[=+\-@\t\r]/', $text) ? "'".$text : $text;
    }
}
