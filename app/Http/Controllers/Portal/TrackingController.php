<?php

namespace App\Http\Controllers\Portal;

use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Http\Controllers\Controller;
use Illuminate\View\View;

class TrackingController extends Controller
{
    public function __invoke(string $token): View
    {
        $deliveryOrder = DeliveryOrder::query()
            ->with(['consignmentNote', 'proofOfDelivery', 'failedDelivery', 'sourceBranch', 'driver'])
            ->where('tracking_token', $token)
            ->firstOrFail();

        // the steps of its consignment and where it is now (user, 3 Dec 2026); a delivery without a consignment (an old
        // one) shows its own details only
        $csn = $deliveryOrder->consignmentNote;
        $csn?->load(\App\Support\PortalDeliveryView::RELATIONS);
        $view = app(\App\Support\PortalDeliveryView::class);

        return view('tracking.show', [
            'deliveryOrder' => $deliveryOrder,
            'csn' => $csn,
            'timeline' => $csn ? $view->timeline($csn) : [],
            'leg' => $view->deliveryOrder($deliveryOrder, false),
        ]);
    }
}
