<?php

namespace App\Domains\MasterData\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class TransferCode extends Model
{
    /** The type of a code as it is shown (user, 13 Nov 2026): Transfer / Break-bulk, and Pickup (was "Incoming PSI"). */
    public const TYPES = [
        'transfer' => 'Transfer / Break-bulk',
        'incoming' => 'Pickup',
    ];

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst((string) $this->type);
    }

    protected $fillable = ['company_id', 'code', 'name', 'destination_branch_id', 'type', 'main_lorry_percent', 'sub_lorry_percent', 'company_percent', 'goods_rate_applies', 'auto_subsheet', 'is_active',
        'over_amount', 'over_main_lorry_percent', 'over_sub_lorry_percent', 'over_company_percent'];

    /**
     * The code's commission shares for a CSN of this sales amount (client's sheet, 31 Dec 2026: JO is 40 / 40 / 20,
     * and 80 / 20 / - for more than RM 200): the second set when the amount is more than `over_amount`.
     *
     * @return array{main: float, sub: float, over: bool}
     */
    public function sharesFor(float $salesAmount): array
    {
        $over = $this->over_amount !== null && $this->over_main_lorry_percent !== null && $salesAmount > (float) $this->over_amount;

        return [
            'main' => (float) ($over ? $this->over_main_lorry_percent : $this->main_lorry_percent),
            'sub' => (float) ($over ? $this->over_sub_lorry_percent : $this->sub_lorry_percent),
            'over' => $over,
        ];
    }

    /**
     * Each company has its own transfer codes (user, 26 Nov 2026): the opened company's are the ones listed and looked
     * up; a new code belongs to the opened company.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('company', function (\Illuminate\Database\Eloquent\Builder $query): void {
            if ($companyId = \App\Support\CurrentCompany::id()) {
                $query->where($query->qualifyColumn('company_id'), $companyId);
            }
        });

        static::creating(function (self $code): void {
            $code->company_id ??= \App\Support\CurrentCompany::id();
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** The lorries given this code (Master Data -> Lorry Database). */
    public function lorries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Lorry::class);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'goods_rate_applies' => 'boolean', 'auto_subsheet' => 'boolean', 'main_lorry_percent' => 'float', 'sub_lorry_percent' => 'float', 'company_percent' => 'float',
            'over_amount' => 'float', 'over_main_lorry_percent' => 'float', 'over_sub_lorry_percent' => 'float', 'over_company_percent' => 'float'];
    }

    public function destinationBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    /** The staff who handle this code's subsheets (assign them to a lorry from the CSN page). */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
