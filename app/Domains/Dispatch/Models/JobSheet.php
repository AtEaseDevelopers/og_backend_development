<?php

namespace App\Domains\Dispatch\Models;

use App\Models\Concerns\BelongsToCompany;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Enums\JobSheetStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class JobSheet extends Model
{
    use \App\Models\Concerns\GuardedByPeriodLock;

    /** Settings > Period Lock: the lock this document is under. */
    public function periodLockDocument(): ?string
    {
        return 'job';
    }

    /** The date now and the date before a change. */
    public function periodLockDates(): array
    {
        return [$this->operating_date, $this->getOriginal('operating_date')];
    }

    use BelongsToCompany;

    use LogsActivity;

    protected $fillable = [
        'number', 'kind', 'parent_job_sheet_id', 'transfer_code', 'company_id', 'operating_branch_id', 'lorry_id', 'driver_id',
        'operating_date', 'status', 'is_shared_dispatch', 'checked_in_at',
        'trip_no', 'checked_in_lorry_id', 'planned_departure_at', 'departed_at', 'arrived_at', 'completed_at',
        // the lorry, driver and attendant as they were when the job got them (client, 26 Nov 2026)
        'lorry_no', 'lorry_type', 'driver_name', 'driver_phone', 'attendant_name', 'attendant_phone',
    ];

    /**
     * A job is a hard record (client, 26 Nov 2026): its lorry no., driver and attendant (names and phones) are copied
     * onto it when it is made or given another lorry / driver, so a later change in Master Data leaves it as it was
     * and only reaches the jobs made after.
     */
    protected static function booted(): void
    {
        static::saving(function (self $sheet): void {
            if (! $sheet->exists || $sheet->isDirty('lorry_id')) {
                $lorry = $sheet->lorry_id ? \App\Domains\MasterData\Models\Lorry::query()->withoutGlobalScopes()->find($sheet->lorry_id) : null;
                $sheet->lorry_no = $lorry?->registration_no;
                $sheet->lorry_type = $lorry?->type;
            }

            if (! $sheet->exists || $sheet->isDirty('driver_id')) {
                $driver = $sheet->driver_id ? \App\Domains\MasterData\Models\Driver::query()->withoutGlobalScopes()->find($sheet->driver_id) : null;
                $sheet->driver_name = $driver?->name;
                $sheet->driver_phone = $driver?->phone;
                $sheet->attendant_name = $driver?->attendant_name;
                $sheet->attendant_phone = $driver?->attendant_phone;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => JobSheetStatus::class,
            'operating_date' => 'date',
            'checked_in_at' => 'datetime',
            'is_shared_dispatch' => 'boolean',
            'trip_no' => 'integer',
            'planned_departure_at' => 'datetime',
            'departed_at' => 'datetime',
            'arrived_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function checkedInLorry(): BelongsTo
    {
        return $this->belongsTo(Lorry::class, 'checked_in_lorry_id');
    }

    public function transfersIn(): HasMany
    {
        return $this->hasMany(JobSheetTransfer::class, 'to_job_sheet_id');
    }

    public function transfersOut(): HasMany
    {
        return $this->hasMany(JobSheetTransfer::class, 'from_job_sheet_id');
    }

    public function tripLabel(): string
    {
        return 'Trip '.($this->trip_no ?: 1);
    }

    public function isOpen(): bool
    {
        return $this->status !== JobSheetStatus::Completed;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function operatingBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'operating_branch_id');
    }

    public function lorry(): BelongsTo
    {
        return $this->belongsTo(Lorry::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(JobSheetTask::class);
    }

    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class);
    }

    public function subsheets(): HasMany
    {
        return $this->hasMany(Subsheet::class);
    }

    /** A transfer job sheet (lorry A's code-J legs), as opposed to a lorry's own trip (client's BA, 3 Nov 2026). */
    public function isTransfer(): bool
    {
        return $this->kind === 'transfer';
    }

    /**
     * The jobs carrying a number in the month of a date: a job number restarts every month (client, 8 Dec 2026), so
     * it is unique within the month of the job's date only.
     */
    public function scopeNumberedInMonth($query, string $number, $date)
    {
        $date = \Illuminate\Support\Carbon::parse($date ?? now());

        return $query->where('number', $number)
            ->whereDate('operating_date', '>=', $date->copy()->startOfMonth()->toDateString())
            ->whereDate('operating_date', '<=', $date->copy()->endOfMonth()->toDateString());
    }

    /**
     * A job of a transfer code with nothing left on it (client, 8 Dec 2026: its CSNs were moved to another code's
     * job). The system keeps it; the job says so and the user removes it.
     */
    public function hasNothingLeft(): bool
    {
        return $this->isTransfer()
            && $this->status === JobSheetStatus::Draft
            && ! $this->tasks()->exists()
            && ! $this->deliveryOrders()->exists()
            && ! $this->subsheets()->exists()
            && ! $this->transferJobSheets()->exists();
    }

    /** A transfer job sheet nobody has picked up yet. */
    public function isUnassigned(): bool
    {
        return $this->isTransfer() && $this->lorry_id === null;
    }

    /** The main job sheet a transfer job sheet was opened from (lorry A's trip). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_job_sheet_id');
    }

    /** The transfer job sheets opened from this trip, one per code. */
    public function transferJobSheets(): HasMany
    {
        return $this->hasMany(self::class, 'parent_job_sheet_id')->orderBy('transfer_code');
    }

    public function scanValidations(): HasMany
    {
        return $this->hasMany(DriverScanValidation::class);
    }
}
