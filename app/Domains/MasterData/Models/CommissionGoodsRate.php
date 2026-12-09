<?php

namespace App\Domains\MasterData\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The company's commission % by the kind of goods (user, 10 Dec 2026), set on Commission Rules: a row per chartered
 * lorry size ('20 FT') and the row without a size for general / loose goods. The lorry is paid the rest
 * (company 19% = lorry 81%). Read by TransferCodeCommission.
 */
class CommissionGoodsRate extends Model
{
    /** The company's % of general / loose goods when a company has no row yet (the client's sheet). */
    public const GENERAL_DEFAULT = 27.0;

    /** A company without any row yet starts from the client's sheet (10 Dec 2026). */
    public const SHEET = ['10 FT' => 27.0, '15 FT' => 27.0, '20 FT' => 19.0, '30 FT' => 17.3, '40 FT' => 12.8];

    protected $fillable = ['company_id', 'size_label', 'company_percent'];

    protected function casts(): array
    {
        return ['company_percent' => 'float'];
    }

    /** @var array<int, array{general: float, sizes: array<string, float>}> */
    protected static array $loaded = [];

    /**
     * @return array{general: float, sizes: array<string, float>} the company's % of general goods and by lorry size
     */
    public static function forCompany(?int $companyId): array
    {
        return static::$loaded[(int) $companyId] ??= (function () use ($companyId): array {
            $rows = static::query()->where('company_id', $companyId)->get(['size_label', 'company_percent']);

            if ($rows->isEmpty()) {
                return ['general' => self::GENERAL_DEFAULT, 'sizes' => self::SHEET];
            }

            return [
                'general' => (float) ($rows->firstWhere('size_label', null)?->company_percent ?? self::GENERAL_DEFAULT),
                'sizes' => $rows->whereNotNull('size_label')->mapWithKeys(fn (self $row) => [mb_strtoupper($row->size_label) => (float) $row->company_percent])->all(),
            ];
        })();
    }

    public static function forget(): void
    {
        static::$loaded = [];
    }
}
