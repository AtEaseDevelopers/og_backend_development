<?php

namespace App\Domains\Commission\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CommissionSlip extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return 'commission';
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [filled($month = $this->batch?->month) ? $month.'-01' : null];
    }

    use BelongsToCompany;

    protected $fillable = [
        'number', 'commission_batch_id', 'company_id', 'source_branch_id', 'driver_id', 'lorry_id',
        'system_amount', 'final_amount', 'psi_amount', 'pso_amount', 'deductions',
        'status', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'system_amount' => 'decimal:2',
            'final_amount' => 'decimal:2',
            'psi_amount' => 'decimal:2',
            'pso_amount' => 'decimal:2',
            'deductions' => 'decimal:2',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CommissionBatch::class, 'commission_batch_id');
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function lorry(): BelongsTo
    {
        return $this->belongsTo(Lorry::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CommissionLineItem::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(CommissionAdjustment::class);
    }

    public function purchaseOrder(): HasOne
    {
        return $this->hasOne(CommissionPurchaseOrder::class);
    }

    /**
     * What each driver earned on this (lorry's) PO: driver name → RM, from its visible lines.
     *
     * @return array<string, float>
     */
    public function driverBreakdown(): array
    {
        return $this->lines()
            ->where('is_hidden', false)
            ->with('driver:id,name')
            ->get()
            ->groupBy(fn ($line) => $line->driver?->name ?? 'Driver removed')
            ->map(fn ($lines) => round((float) $lines->sum('amount'), 2))
            ->sortKeys()
            ->all();
    }

    /** "Ali RM 120.00 · Ahmad RM 80.00" */
    /**
     * The Purchase Order number shown for the slip (client, 9 Dec 2026: YYMM/XX/lorry no, e.g. 2612/KL/JFR7300, on
     * the PO from the start - it showed the slip's CS-KL-… until the batch's PO/PI were generated): the number of its
     * purchase order once generated, else the same format worked from the batch's month, the location code and the lorry.
     */
    public function poNumber(): string
    {
        return $this->purchaseOrder?->po_number ?? static::poNumberBase($this->batch, $this);
    }

    /** YYMM/XX/lorry no: the batch's month, the location code, the lorry's registration (a driver's own slip: the driver's name). */
    public static function poNumberBase(?CommissionBatch $batch, self $slip): string
    {
        $month = preg_match('/^(\d{2})(\d{2})-(\d{2})$/', (string) $batch?->month, $m) ? $m[2].$m[3] : now()->format('ym');
        $lorry = strtoupper(preg_replace('/\s+/', '', (string) ($slip->lorry?->registration_no ?? '')))
            ?: strtoupper((string) \Illuminate\Support\Str::slug((string) ($slip->driver?->name ?? 'DRIVER'), ''));

        return $month.'/'.\App\Services\DocumentNumberingService::locationCode((int) ($batch?->source_branch_id ?? $slip->source_branch_id)).'/'.$lorry;
    }

    public function driverBreakdownText(): string
    {
        return collect($this->driverBreakdown())->map(fn (float $amount, string $name) => $name.' RM '.number_format($amount, 2))->implode(' · ');
    }
}
