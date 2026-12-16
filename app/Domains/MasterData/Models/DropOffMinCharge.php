<?php

namespace App\Domains\MasterData\Models;

use App\Enums\DropOffType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Minimum charge per destination drop-off type (section B). The exact formula is still
 * pending O&G confirmation; this table lets Admin maintain the values in the meantime.
 */
class DropOffMinCharge extends Model
{
    /**
     * Per company (user, 28 Oct 2026): in the panel every query sees the current company's rows only, and a new row
     * belongs to the current company. Outside a company (console, migrations) nothing is filtered.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $query): void {
            if ($branchId = \App\Support\CurrentCompany::branchId()) {
                $query->where($query->qualifyColumn('branch_id'), $branchId);
            }
        });

        static::creating(function (self $row): void {
            $row->branch_id ??= \App\Support\CurrentCompany::branchId();
            // a type is added by its name (client, 17 Dec 2026): Jetty is kept as "jetty"; a built-in type has its name
            if (blank($row->drop_off_type)) {
                $row->drop_off_type = \App\Support\DropOffTypes::valueForName((string) $row->name);
            }
            if (blank($row->name)) {
                $row->name = DropOffType::tryFrom((string) $row->drop_off_type)?->getLabel() ?? \Illuminate\Support\Str::headline((string) $row->drop_off_type);
            }
        });

        static::saved(fn () => \App\Support\DropOffTypes::flush());
        static::deleted(fn () => \App\Support\DropOffTypes::flush());
    }

    protected $fillable = ['branch_id', 'drop_off_type', 'name', 'minimum_charge', 'is_active', 'remarks'];

    protected function casts(): array
    {
        return [
            'minimum_charge' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Active minimum for a drop-off type: branch-specific first, then global. */
    public static function minimumFor(DropOffType|string|null $type, ?int $branchId): ?float
    {
        $value = $type instanceof DropOffType ? $type->value : $type;

        if (! $value) {
            return null;
        }

        $row = static::query()
            ->where('drop_off_type', $value)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->orderByRaw('branch_id is null')
            ->first();

        return $row ? (float) $row->minimum_charge : null;
    }

    /**
     * The company's minimum charge of a drop-off type (user, 9 Dec 2026: applied on Create order and Create
     * quotation): 0 when the type has no active row, and for Default. The company being viewed unless one is given.
     */
    public static function amountFor(DropOffType|string|null $type, ?int $branchId = null): float
    {
        $value = $type instanceof DropOffType ? $type->value : $type;

        if (! $value || $value === DropOffType::Default->value) {
            return 0.0;
        }

        return (float) (static::minimumFor($value, $branchId ?? \App\Support\CurrentCompany::branchId()) ?? 0);
    }
}
