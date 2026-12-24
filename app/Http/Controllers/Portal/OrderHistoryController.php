<?php

namespace App\Http\Controllers\Portal;

use App\Domains\Quotation\Models\PortalEnquiry;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\OrderType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\UsesPortalCustomer;
use App\Support\PortalBadge;
use App\Support\PortalOrderRow;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * Section P: the customer's orders - "My Orders" of the client's portal design (user, 3 Dec 2026): one row an order
 * with one status and the next thing to do (PortalOrderRow), a search box, More filters (dates, payment type) and the
 * tabs All orders / Review quotation / Payment needed / In progress / Completed. An order form not priced yet is listed too.
 */
class OrderHistoryController extends Controller
{
    use UsesPortalCustomer;

    public function __invoke(Request $request): View
    {
        $customer = $this->portalCustomer();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string'],
            'type' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'tab' => ['nullable', 'string', 'max:20'],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));
        $tab = array_key_exists((string) ($filters['tab'] ?? ''), PortalOrderRow::GROUPS) ? (string) $filters['tab'] : '';

        $quotations = Quotation::query()
            ->with(['branch', 'fromLocation:id,name', 'toLocation:id,name', 'paymentSubmissions', 'onlinePayments', 'creditApprovalRequests', 'consignmentNotes:id,quotation_id,number,status', 'invoices', 'proformaInvoice', 'portalEnquiry:id,order_number'])
            ->where('customer_id', $customer->id)
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('number', 'like', "%{$search}%")
                // the order form no. and the CSN no. shown on the list (user, 19 Dec 2026)
                ->orWhereHas('portalEnquiry', fn ($e) => $e->where('order_number', 'like', "%{$search}%"))
                ->orWhereHas('consignmentNotes', fn ($c) => $c->where('number', 'like', "%{$search}%"))
                ->orWhere('customer_do_number', 'like', "%{$search}%")
                // the destination: the receiver, the address, or the area
                ->orWhere('consignee_name', 'like', "%{$search}%")
                ->orWhere('drop_off_location', 'like', "%{$search}%")
                ->orWhereHas('toLocation', fn ($l) => $l->where('name', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            // the payment type of the order (user, 2 Dec 2026)
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('order_type', $t))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->latest()
            ->limit(1000)
            ->get();

        // the order forms O&G has not priced yet: no order record of their own
        $enquiries = filled($filters['status'] ?? null) ? collect() : PortalEnquiry::query()
            ->where('customer_id', $customer->id)
            ->whereDoesntHave('quotations')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('reference_no', 'like', "%{$search}%")->orWhere('order_number', 'like', "%{$search}%")))
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('order_type', $t))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->latest()
            ->limit(200)
            ->get();

        $rows = $quotations->map(fn (Quotation $q) => PortalOrderRow::forQuotation($q))
            ->concat($enquiries->map(fn (PortalEnquiry $e) => PortalOrderRow::forEnquiry($e)))
            ->sortByDesc('date')
            ->values();
        $counts = ['' => $rows->count()] + collect(PortalOrderRow::GROUPS)->map(fn ($label, $group) => $rows->where('group', $group)->count())->all();
        $shown = $tab === '' ? $rows : $rows->where('group', $tab)->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 20;

        return view('portal.orders', [
            'orders' => new LengthAwarePaginator($shown->forPage($page, $perPage)->values(), $shown->count(), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]),
            'filters' => $filters,
            'tab' => $tab,
            'counts' => $counts,
            'types' => collect(OrderType::cases())->mapWithKeys(fn (OrderType $t) => [$t->value => trim(strip_tags(PortalBadge::orderType($t)))])->all(),
        ]);
    }
}
