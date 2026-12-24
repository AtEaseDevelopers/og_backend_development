<?php

namespace App\Http\Controllers\Portal;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Models\PortalEnquiry;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\CsnStatus;
use App\Enums\QuotationStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\UsesPortalCustomer;
use App\Support\StatementData;
use Illuminate\View\View;

class DashboardController extends Controller
{
    use UsesPortalCustomer;

    public function __invoke(): View
    {
        $customer = $this->portalCustomer();

        if (! config('og.portal_full_menu')) {
            return view('portal.dashboard', [
                'customer' => $customer,
            'credit' => \App\Support\PortalCredit::forCustomer($customer),
                'enquiries' => PortalEnquiry::query()->where('customer_id', $customer->id)->latest()->limit(20)->get(),
            ]);
        }

        $quotations = Quotation::query()
            ->with(['branch', 'fromLocation:id,name', 'toLocation:id,name', 'paymentSubmissions', 'onlinePayments', 'creditApprovalRequests', 'consignmentNotes:id,quotation_id,number,status', 'invoices', 'proformaInvoice', 'portalEnquiry:id,order_number'])
            ->where('customer_id', $customer->id)
            ->latest()
            ->limit(10)
            ->get();

        // "Needs your attention" and "Payment to complete" of the Overview (the client's portal design, user 3 Dec
        // 2026): the orders with a quotation to review or a cash payment to make - worked out as the lists do
        $open = Quotation::query()
            ->with(['branch', 'paymentSubmissions', 'onlinePayments', 'creditApprovalRequests', 'consignmentNotes:id,quotation_id,number,status', 'invoices', 'proformaInvoice', 'portalEnquiry:id,order_number'])
            ->where('customer_id', $customer->id)
            ->whereIn('status', [QuotationStatus::Sent->value, QuotationStatus::PendingReview->value, QuotationStatus::Accepted->value, QuotationStatus::Confirmed->value, QuotationStatus::Converted->value])
            ->latest()
            ->limit(500)
            ->get()
            ->map(fn (Quotation $q) => ['row' => \App\Support\PortalOrderRow::forQuotation($q), 'due' => max(0, (float) $q->total_amount - (float) $q->paid_amount)]);

        $csns = ConsignmentNote::query()
            ->with('deliveryOrder')
            ->where('customer_id', $customer->id)
            ->latest()
            ->limit(5)
            ->get();

        $statement = app(StatementData::class)->build($customer);

        return view('portal.dashboard', [
            'customer' => $customer,
            'credit' => \App\Support\PortalCredit::forCustomer($customer),
            'quotations' => $quotations,
            // orders just submitted, not priced yet: no order record of their own, listed in Recent orders too
            // (user, 1 Dec 2026: a new order showed only in the list at the bottom of the page)
            'submitted' => PortalEnquiry::query()->where('customer_id', $customer->id)->whereDoesntHave('quotations')->latest()->limit(10)->get(),
            'csns' => $csns,
            'enquiries' => PortalEnquiry::query()->where('customer_id', $customer->id)->latest()->limit(10)->get(),
            'overview' => [
                'attention' => $open->whereIn('row.group', \App\Support\PortalOrderRow::TO_DO)->count(),
                'quote' => $open->where('row.group', 'quote')->count(),
                'to_pay' => round((float) $open->where('row.status.label', 'Payment needed')->sum('due'), 2),
            ],
            'counts' => [
                'awaiting_you' => Quotation::query()->where('customer_id', $customer->id)
                    ->whereIn('status', [QuotationStatus::Sent->value, QuotationStatus::PendingReview->value])->count(),
                'in_transit' => ConsignmentNote::query()->where('customer_id', $customer->id)
                    ->whereIn('status', [CsnStatus::Assigned->value, CsnStatus::InTransit->value])->count(),
                'delivered_30d' => ConsignmentNote::query()->where('customer_id', $customer->id)
                    ->where('status', CsnStatus::Delivered->value)->where('updated_at', '>=', now()->subDays(30))->count(),
                'outstanding' => $statement['outstanding'],
            ],
        ]);
    }
}
