<?php

namespace App\Filament\Resources\FailedDeliveryResource\Pages;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\ReceiveFailedDeliveryAtWarehouse;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Filament\Pages\DeliveryMonitoring;
use App\Filament\Resources\FailedDeliveryResource;
use App\Support\CurrentCompany;
use App\Support\FailedDeliveryReviewData;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Throwable;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Concerns\HasExcelColumnFilters;

class ListFailedDeliveries extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = FailedDeliveryResource::class;

    protected static string $view = 'filament.resources.failed-delivery-resource.pages.list-failed-deliveries';

    public ?string $filterDeliveryDate = null;

    public ?string $filterBranchId = null;

    public ?string $filterDriverId = null;

    public ?string $filterLorryId = null;

    public ?string $filterJobSheetId = null;

    public ?string $filterSearch = null;

    /** Receive at warehouse: what was typed / scanned, and what was scanned in this session (newest first). */
    public string $warehouseScan = '';

    /** @var list<array{id: int, number: string, customer: ?string, returned: bool, message: string, tone: string}> */
    public array $warehouseScanLog = [];

    public function mount(): void
    {
        parent::mount();

        $this->filterDeliveryDate = now()->format('Y-m-d');
    }

    public function getHeading(): string
    {
        return 'Failed Delivery Review';
    }

    public function getSubheading(): ?string
    {
        // no text under the page title (user, 28 Oct 2026)
        return null;
    }

    public function applyFilters(): void
    {
        // Re-render with current filter state.
    }

    /** The review is always for one day: clearing the date picker goes back to today. */
    public function updatedFilterDeliveryDate(): void
    {
        if (blank($this->filterDeliveryDate)) {
            $this->filterDeliveryDate = now()->format('Y-m-d');
        }
    }

    public function resetFilters(): void
    {
        $this->filterDeliveryDate = now()->format('Y-m-d');
        $this->filterBranchId = null;
        $this->filterDriverId = null;
        $this->filterLorryId = null;
        $this->filterJobSheetId = null;
        $this->filterSearch = null;
    }

    /** @return array<string, mixed> */
    public function getReviewData(): array
    {
        return app(FailedDeliveryReviewData::class)->for($this->currentFilters());
    }

    /** @return array<string, mixed> */
    protected function currentFilters(): array
    {
        return [
            'delivery_date' => $this->filterDeliveryDate,
            'branch_id' => $this->filterBranchId,
            'driver_id' => $this->filterDriverId,
            'lorry_id' => $this->filterLorryId,
            'job_sheet_id' => $this->filterJobSheetId,
            'search' => $this->filterSearch,
        ];
    }

    /** @return array<int|string, string> */
    public function branchFilterOptions(): array
    {
        return Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<int|string, string> */
    public function jobSheetFilterOptions(): array
    {
        $query = JobSheet::query()->orderByDesc('id');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        if (filled($this->filterDeliveryDate)) {
            $query->whereDate('operating_date', $this->filterDeliveryDate);
        }

        return $query->limit(100)->pluck('number', 'id')->all();
    }

    /** @return array<int|string, string> */
    public function driverFilterOptions(): array
    {
        $query = Driver::query()->where('is_active', true)->orderBy('name');

        if ($companyId = CurrentCompany::id()) {
            $query->where(function (Builder $q) use ($companyId): void {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->pluck('name', 'id')->all();
    }

    /** @return array<int|string, string> */
    public function lorryFilterOptions(): array
    {
        $query = Lorry::query()->where('is_active', true)->orderBy('registration_no');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->pluck('registration_no', 'id')->all();
    }

    /** A scanned / typed CSN number (or the CSN's QR token, or the delivery order number): its failed delivery is back at the warehouse. */
    public function scanWarehouseReceipt(?string $value = null): void
    {
        $needle = trim((string) ($value ?? $this->warehouseScan));
        $this->warehouseScan = '';

        if ($needle === '') {
            return;
        }

        $csn = ConsignmentNote::query()
            ->when(CurrentCompany::id(), fn (Builder $q, $id) => $q->where('company_id', $id))
            ->where(fn (Builder $q) => $q->where('number', $needle)->orWhere('qr_token', $needle)
                ->orWhereHas('deliveryOrders', fn (Builder $do) => $do->where('number', $needle)))
            ->first();

        if (! $csn) {
            $this->logWarehouseScan(null, $needle, null, false, 'No CSN found for "'.$needle.'".', 'danger');

            return;
        }

        $failed = ReceiveFailedDeliveryAtWarehouse::openFor($csn);

        if (! $failed) {
            $this->logWarehouseScan(null, $csn->number, $csn->customer_name, false, 'No failed delivery is waiting for this CSN.', 'warning');

            return;
        }

        try {
            $failed = app(ReceiveFailedDeliveryAtWarehouse::class)->execute($failed, auth()->user());
            $this->logWarehouseScan($failed->id, $csn->number, $csn->customer_name, true, 'Received at '.$failed->received_location.'.', 'success');
        } catch (Throwable $e) {
            $this->logWarehouseScan(null, $csn->number, $csn->customer_name, false, $e->getMessage(), 'warning');
        }
    }

    /** Undo a scan from the scan window: the goods are not back after all. */
    public function undoWarehouseReceipt(int $failedId): void
    {
        $failed = FailedDeliveryResource::getEloquentQuery()->find($failedId);

        if (! $failed) {
            return;
        }

        try {
            app(ReceiveFailedDeliveryAtWarehouse::class)->undo($failed, auth()->user());
            $this->warehouseScanLog = array_map(fn (array $row) => $row['id'] === $failedId
                ? array_merge($row, ['returned' => false, 'message' => 'Marked as not received.', 'tone' => 'gray'])
                : $row, $this->warehouseScanLog);
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    private function logWarehouseScan(?int $id, string $number, ?string $customer, bool $received, string $message, string $tone): void
    {
        array_unshift($this->warehouseScanLog, ['id' => (int) $id, 'number' => $number, 'customer' => $customer, 'returned' => $received, 'message' => $message, 'tone' => $tone]);
        $this->warehouseScanLog = array_slice($this->warehouseScanLog, 0, 30);
    }

    protected function getHeaderActions(): array
    {
        return [
            // the goods of a failed delivery are back (client, 6 Dec 2026): scan or type the CSN number
            Actions\Action::make('receiveAtWarehouse')
                ->label('Receive at warehouse')
                ->icon('heroicon-o-qr-code')
                ->modalHeading('Receive at warehouse')
                ->modalDescription('Scan the QR code on the CSN of the goods that came back, or type the CSN number and press Enter. Each scan records the goods as back at the warehouse, waiting for a lorry.')
                ->modalContent(fn () => view('filament.resources.consignment-note-resource.partials.return-scan', [
                    'scanModel' => 'warehouseScan', 'scanMethod' => 'scanWarehouseReceipt', 'scanUndo' => 'undoWarehouseReceipt',
                    'scanLogName' => 'warehouseScanLog', 'scanButton' => 'Receive', 'scanUndoLabel' => 'Not received',
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Done')
                ->modalWidth('2xl')
                ->mountUsing(function (): void {
                    $this->warehouseScan = '';
                    $this->warehouseScanLog = [];
                }),
            Actions\Action::make('backToMonitoring')
                ->label('Back to Delivery Monitoring')
                ->color('gray')
                ->url(fn (): string => Filament::getTenant()
                    ? DeliveryMonitoring::getUrl([], true, null, Filament::getTenant())
                    : DeliveryMonitoring::getUrl()),
        ];
    }
}
