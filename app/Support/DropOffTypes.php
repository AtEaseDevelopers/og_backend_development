<?php

namespace App\Support;

use App\Enums\DropOffType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The drop-off types staff choose from (client, 17 Dec 2026: a type such as Jetty is added by staff). The list is
 * the company's Drop-off Minimum Charges page: "Default" first, then every active row of the page by its name.
 * A record keeps the short value of its type (jetty, construction ...); the name is read from the page.
 */
class DropOffTypes
{
    /** @var array<string, list<object>> */
    private static array $rows = [];

    /** @return array<string, string> value => name */
    public static function options(?int $branchId = null): array
    {
        $branchId ??= CurrentCompany::branchId();
        $rows = $branchId ? self::rows($branchId) : [];

        // no company (console), or a company without a row yet: the built-in list
        if ($rows === []) {
            return DropOffType::options();
        }

        $options = [DropOffType::Default->value => DropOffType::Default->getLabel()];

        foreach ($rows as $row) {
            if ($row->is_active) {
                $options[(string) $row->drop_off_type] = self::rowName($row);
            }
        }

        return $options;
    }

    /** The name of a type: the company's name of it, else the name any company gave it, else the value in words. */
    public static function label(?string $value, ?int $branchId = null): string
    {
        $value = trim((string) $value);

        if ($value === '' || $value === DropOffType::Default->value) {
            return (string) DropOffType::Default->getLabel();
        }

        $branchId ??= CurrentCompany::branchId();

        foreach ($branchId ? [self::rows($branchId), self::rows(null)] : [self::rows(null)] as $rows) {
            foreach ($rows as $row) {
                if ((string) $row->drop_off_type === $value) {
                    return self::rowName($row);
                }
            }
        }

        return (string) (DropOffType::tryFrom($value)?->getLabel() ?? Str::headline($value));
    }

    /** The value kept on a record: the type as given, "default" when blank. */
    public static function value(?string $value): string
    {
        return trim((string) $value) ?: DropOffType::Default->value;
    }

    /** The type named in a price list file: a built-in name, or a name on the page; null when unknown. */
    public static function fromLabel(?string $label, ?int $branchId = null): ?string
    {
        if ($type = DropOffType::fromLabel($label)) {
            return $type->value;
        }

        $key = mb_strtolower(trim((string) $label));
        $branchId ??= CurrentCompany::branchId();

        foreach (self::rows($branchId) as $row) {
            if (mb_strtolower(self::rowName($row)) === $key || (string) $row->drop_off_type === $key) {
                return (string) $row->drop_off_type;
            }
        }

        return null;
    }

    /** The value of a new type from its name: "Jetty" = jetty, "Shopping Centre" = supermarket (the built-in value). */
    public static function valueForName(string $name): string
    {
        return DropOffType::fromLabel($name)?->value ?? Str::limit(Str::slug($name, '_'), 30, '');
    }

    public static function flush(): void
    {
        self::$rows = [];
    }

    /** @return list<object> the rows of a company, or of every company (null) */
    private static function rows(?int $branchId): array
    {
        $key = (string) ($branchId ?? 'all');

        // kept for the request; the tests share one process over many databases, so they read it each time
        if (isset(self::$rows[$key]) && ! app()->runningUnitTests()) {
            return self::$rows[$key];
        }

        if (! Schema::hasTable('drop_off_min_charges')) {
            return self::$rows[$key] = [];
        }

        $named = Schema::hasColumn('drop_off_min_charges', 'name');

        return self::$rows[$key] = DB::table('drop_off_min_charges')
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->orderBy('id')
            ->get($named ? ['drop_off_type', 'name', 'is_active'] : ['drop_off_type', 'is_active'])
            ->all();
    }

    private static function rowName(object $row): string
    {
        $name = trim((string) ($row->name ?? ''));

        return $name !== '' ? $name : (string) (DropOffType::tryFrom((string) $row->drop_off_type)?->getLabel() ?? Str::headline((string) $row->drop_off_type));
    }
}
