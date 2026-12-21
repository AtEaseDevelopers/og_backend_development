<?php

namespace App\Http\Controllers\Admin;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\SaLocation;
use App\Filament\Pages\ReportDetail;
use App\Http\Controllers\Controller;
use App\Support\CurrentBranch;
use App\Support\CurrentCompany;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Daily Cash Bill Closing report as a PDF in a new tab, to print (user, 22 Dec 2026; the client's sample "Cash Bill
 * Listing by Receipt Date"): the rows of Reports > Daily Cash Bill Closing with the totals of cash, bank in, eWallet.
 */
class CashBillClosingPdfController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless(Filament::auth()->user(), 403);
        abort_unless(ReportDetail::canAccess(), 403);

        $day = fn (?string $value): ?string => rescue(fn () => filled($value) ? Carbon::parse($value)->toDateString() : null, null, false);
        $from = $day($request->query('from')) ?? now()->toDateString();
        $until = $day($request->query('until')) ?? $from;

        $company = Filament::getTenant() ?? CurrentCompany::get();
        $data = static::data($company, CurrentBranch::id() ?? $company?->branch_id, $request->query('branch'), $from, $until);

        return Pdf::loadView('pdf.cash-bill-closing', $data)
            ->setPaper('a4', 'landscape')
            ->stream('cash-bill-closing-'.$from.($until !== $from ? '-to-'.$until : '').'.pdf');
    }

    /** Daily COD Closing report (client's sample "Advance Taken Receipt Listing by Date", 22 Dec 2026). */
    public function cod(Request $request): Response
    {
        abort_unless(Filament::auth()->user(), 403);
        abort_unless(ReportDetail::canAccess(), 403);

        $day = fn (?string $value): ?string => rescue(fn () => filled($value) ? Carbon::parse($value)->toDateString() : null, null, false);
        $from = $day($request->query('from')) ?? now()->toDateString();
        $until = $day($request->query('until')) ?? $from;

        return Pdf::loadView('pdf.cod-closing', static::codData(Filament::getTenant() ?? CurrentCompany::get(), $from, $until))
            ->setPaper('a4')
            ->stream('cod-closing-'.$from.($until !== $from ? '-to-'.$until : '').'.pdf');
    }

    /** Daily Total Cash Receipt Report for the accounts team (client, via user 22 Dec 2026). */
    public function total(Request $request): Response
    {
        abort_unless(Filament::auth()->user(), 403);
        abort_unless(ReportDetail::canAccess(), 403);

        $day = fn (?string $value): ?string => rescue(fn () => filled($value) ? Carbon::parse($value)->toDateString() : null, null, false);
        $from = $day($request->query('from')) ?? now()->toDateString();
        $until = $day($request->query('until')) ?? $from;
        $company = Filament::getTenant() ?? CurrentCompany::get();

        return Pdf::loadView('pdf.total-cash-receipt', [
            'company_name' => $company?->name ?: 'O&G Transport',
            'from' => Carbon::parse($from),
            'until' => Carbon::parse($until),
            'data' => \App\Support\DailyCashReceipt::data(CurrentBranch::id() ?? $company?->branch_id, $from, $until),
        ])->setPaper('a4')->stream('total-cash-receipt-'.$from.($until !== $from ? '-to-'.$until : '').'.pdf');
    }

    /** @return array<string, mixed> */
    public static function codData(?Company $company, string $from, string $until): array
    {
        $query = ReportDetail::codClosingQuery($from, $until);

        return [
            'company_name' => $company?->name ?: 'O&G Transport',
            'from' => Carbon::parse($from),
            'until' => Carbon::parse($until),
            // bank in first, then cash, as the sample
            'groups' => collect(['bank_in', 'cash'])
                ->mapWithKeys(fn ($method) => [$method => (clone $query)->get()->filter(fn ($h) => ($h->method ?: 'cash') === $method)->values()])
                ->filter(fn ($rows) => $rows->isNotEmpty()),
            'summary' => ReportDetail::codClosingSummaryOf($query),
        ];
    }

    /** @return array<string, mixed> */
    public static function data(?Company $company, int|string|null $branchId, int|string|null $locationId, string $from, string $until): array
    {
        $location = filled($locationId) ? SaLocation::query()->find($locationId) : null;
        $query = ReportDetail::closingQuery($branchId, $location?->id, $from, $until);

        return [
            'company_name' => $company?->name ?: 'O&G Transport',
            'branch' => $location ? $location->code.' '.$location->name : 'All branches',
            'from' => Carbon::parse($from),
            'until' => Carbon::parse($until),
            // a day's payments under the day they were received
            'days' => (clone $query)->get()->groupBy(fn ($payment) => $payment->created_at?->format('d/m/Y')),
            'summary' => ReportDetail::closingSummaryOf($query),
        ];
    }
}
