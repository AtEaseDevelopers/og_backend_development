<?php

namespace App\Support;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Enums\DropOffType;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A customer's special prices as an Excel file (user, 10 Nov 2026), in the layout of the client's "O&G Customer
 * Pricing Setup Template - Special Price": one sheet named by the debtor code, the customer's name and debtor code
 * on top, then the template's column titles on the "Record No." row and one row per price row (product, route,
 * drop-off type, minimum charges, dates and the quantity ranges A–E). The template's columns come first, in its
 * order, so the file can be imported back (Customers → Import special price); the system's extra columns (extra
 * drop-off charge, fixed charges, where the price came from) follow them.
 */
class SpecialPriceExport
{
    private const RANGES = ['a', 'b', 'c', 'd', 'e'];

    /** The row of the column titles (the template's: row 6, data from row 7). */
    private const HEADER_ROW = 6;

    public static function filename(Customer $customer): string
    {
        return 'Special Price - '.Str::slug($customer->code ?: 'customer').' - '.Str::limit(preg_replace('/[^\w\s&.-]/u', '', (string) $customer->company_name), 60, '').' - '.now()->format('Y-m-d').'.xlsx';
    }

    /**
     * The customer's special prices as a PDF, in the layout of the quotation PDF (user, 30 Nov 2026; a table of the
     * price rows before): the same letterhead and billing block, a column per drop-off location, each product with a
     * line per quantity range, the chartered lorries in their own block, the minimum charges under them. It is the
     * quotation document of a quotation made up from the special price rows (not saved), titled SPECIAL PRICE.
     */
    public static function downloadPdf(Customer $customer): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $output = app(\App\Http\Controllers\Admin\QuotePdfController::class)->build(static::asQuote($customer), 'SPECIAL PRICE')->output();
        $name = preg_replace('/\.xlsx$/', '.pdf', static::filename($customer));

        return response()->streamDownload(fn () => print($output), $name, ['Content-Type' => 'application/pdf']);
    }

    /**
     * A quotation holding the customer's special prices, one row per price row (product, pickup and drop-off
     * location, drop-off type, minimum charges, quantity ranges): what the quotation PDF prints. Never saved.
     */
    public static function asQuote(Customer $customer): \App\Domains\Quotation\Models\Quote
    {
        $branch = $customer->branch_id ? Branch::query()->find($customer->branch_id) : CurrentCompany::branch();
        $locations = \App\Domains\MasterData\Models\Location::query()->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim((string) $name)) => $id]);
        // every product a price row names, as the Special price tab lists them (also one of another branch)
        $products = Uom::query()->withoutGlobalScopes()->get(['id', 'name', 'code'])->keyBy('id');
        $pairs = [];

        foreach (\App\Filament\Resources\CustomerResource::specialPrices($customer) as $price) {
            $uom = $products->get($price['uom_id']);

            if (! $uom) {
                continue;
            }

            $pickup = filled($price['pickup_location'] ?? null) ? ($locations[mb_strtolower(trim((string) $price['pickup_location']))] ?? null) : null;
            $pairs[] = [
                'from_location_id' => $pickup,
                'to_location_id' => $price['location_id'] ?? null,
                'drop_off_type' => ($price['drop_off_type'] ?? '') ?: DropOffType::Default->value,
                'extra_charge' => '',
                'items' => [[
                    'catalog_key' => 'uom:'.$uom->id,
                    'item_name' => $uom->name,
                    'uom' => $uom->code,
                    'special' => array_merge(UomPriceRows::blankRow(), array_intersect_key($price, UomPriceRows::blankRow())),
                ]],
            ];
        }

        $quote = new \App\Domains\Quotation\Models\Quote([
            'company_id' => $customer->company_id ?: CurrentCompany::id(),
            'branch_id' => $branch?->id,
            'customer_id' => $customer->id,
            'quote_date' => now()->toDateString(),
            'type' => \App\Domains\Quotation\Models\Quote::TYPE_CUSTOMER,
            'status' => \App\Domains\Quotation\Models\Quote::PENDING,
            'form' => [],
            'pairs' => $pairs,
        ]);
        // what stands under the barcode: not a quotation number
        $quote->number = 'SP-'.($customer->code ?: $customer->id);
        $quote->setRelation('customer', $customer);
        $quote->setRelation('lead', null);
        $quote->setRelation('branch', $branch);
        $quote->setRelation('creator', auth()->user());

        return $quote;
    }

    public static function download(Customer $customer): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'og-sp-').'.xlsx';
        static::write($customer, $path);

        return response()->download($path, static::filename($customer), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** Writes the workbook to a file. */
    public static function write(Customer $customer, string $path): void
    {
        static::writeWorkbook([$customer], $path);
        static::fixSheetView($path);
    }

    /**
     * Every customer's special prices in one workbook (client, 16 Nov 2026): one sheet per customer, named by its
     * debtor code — the layout "Import special price" reads, so the prices can be amended in Excel in bulk and
     * imported back. Only the customers of the current company that have a special price.
     */
    public static function downloadAll(): BinaryFileResponse
    {
        $codes = UomRateTier::query()->whereNotNull('customer_code')->where('customer_code', '!=', '')->distinct()->pluck('customer_code');
        $customers = Customer::query()
            ->when(CurrentCompany::id(), fn ($q, $id) => $q->where('company_id', $id))
            ->whereIn('code', $codes)
            ->orderBy('code')
            ->get()
            ->unique(fn (Customer $c) => strtoupper(trim((string) $c->code)))
            ->values()
            ->all();

        $path = tempnam(sys_get_temp_dir(), 'og-sp-').'.xlsx';
        static::writeWorkbook($customers, $path);
        static::fixSheetView($path);

        return response()->download($path, 'Special Price - all customers - '.now()->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /**
     * OpenSpout writes the sheet view's "show zeros" as showZeroes, which is not an Excel attribute (Excel may offer
     * to repair the file, other readers refuse it): the right name is showZeros.
     */
    private static function fixSheetView(string $path): void
    {
        $zip = new \ZipArchive();

        if ($zip->open($path) !== true) {
            return;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (str_starts_with($name, 'xl/worksheets/') && str_ends_with($name, '.xml')) {
                $xml = (string) $zip->getFromIndex($i);

                if (str_contains($xml, 'showZeroes=')) {
                    $zip->addFromString($name, str_replace('showZeroes=', 'showZeros=', $xml));
                }
            }
        }

        $zip->close();
    }

    /** @param  list<Customer>  $customers  one sheet each */
    private static function writeWorkbook(array $customers, string $path): void
    {
        $sheets = array_map(fn (Customer $customer) => ['customer' => $customer, 'rows' => static::rows($customer)], $customers);
        $hasFixed = collect($sheets)->flatMap(fn (array $s) => $s['rows'])->contains(fn (array $row) => collect(self::RANGES)->contains(fn ($l) => filled($row["range_{$l}_fixed"] ?? null)));
        $headers = static::headers($hasFixed);
        $lastColumn = count($headers) - 1;

        $options = new Options();
        $widths = [10, 14, 15, 30, 16, 16, 20, 11, 11, 11, 11, 11, 11, 11, 11, 18, 20, 16, 14, 16, 14, 13, 13];
        foreach ($widths as $i => $width) {
            $options->setColumnWidth($width, $i + 1);
        }
        $options->setColumnWidthForRange(11, count($widths) + 1, $lastColumn + 1);
        foreach (array_keys($sheets ?: [0]) as $sheetIndex) {
            $options->mergeCells(0, 3, min(22, $lastColumn), 3, $sheetIndex);
            $options->mergeCells(0, 4, min(22, $lastColumn), 4, $sheetIndex);
        }

        $writer = new Writer($options);
        $writer->openToFile($path);

        $title = (new Style())->setFontBold()->setFontSize(16);
        $name = (new Style())->setFontBold()->setFontSize(12);
        $note = (new Style())->setFontItalic()->setFontColor('595959')->setShouldWrapText(false);
        $head = (new Style())->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('1F3864')->setShouldWrapText()->setCellVerticalAlignment('center');
        $cell = (new Style())->setBackgroundColor('FFF2CC');
        $money = (new Style())->setBackgroundColor('FFF2CC')->setFormat('#,##0.00');
        $date = (new Style())->setBackgroundColor('FFF2CC')->setFormat('dd/mm/yyyy');
        $moneyColumns = ['pickup_min_charge', 'construction_min_charge', 'drop_off_min_charge', 'extra_drop_charge'];
        $names = [];

        if ($sheets === []) {
            $writer->addRow(Row::fromValues(['', 'No customer has a special price.'], $note));
        }

        foreach ($sheets as $sheetIndex => ['customer' => $customer, 'rows' => $rows]) {
        $sheet = $sheetIndex === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
        $sheetName = Str::limit(preg_replace('/[\\\\\/?*\[\]:]/', '-', $customer->code ?: 'Special price'), 31, '');
        // a sheet name is used once in a workbook
        for ($n = 2; in_array(strtolower($sheetName), $names, true); $n++) {
            $sheetName = Str::limit($sheetName, 27, '').' ('.$n.')';
        }
        $names[] = strtolower($sheetName);
        $sheet->setName($sheetName);
        $sheet->setSheetView((new SheetView())->setFreezeRow(self::HEADER_ROW + 1)->setFreezeColumn('E'));

        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['O&G Customer Special Price List'], $title));
        $writer->addRow(Row::fromValues([trim(($customer->company_name ?? '').' · Debtor code '.($customer->code ?? '—'))], $name));
        $writer->addRow(Row::fromValues([
            'Exported '.now()->format('d/m/Y H:i').(auth()->user() ? ' by '.auth()->user()->name : '').' · '.count($rows).' price row(s), each with up to five quantity ranges (A–E) · prices in RM.',
        ], $note));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues($headers, $head));

        foreach ($rows as $index => $row) {
            $cells = [];

            foreach (static::fields($hasFixed) as $field) {
                $value = $field === 'record_no' ? $index + 1 : ($row[$field] ?? null);

                if ($value === null || $value === '') {
                    $cells[] = Cell::fromValue(null, $cell);
                } elseif (in_array($field, ['effective_from', 'expires_on'], true)) {
                    $cells[] = Cell::fromValue(\Carbon\Carbon::parse($value)->toDateTimeImmutable(), $date);
                } elseif (in_array($field, $moneyColumns, true) || str_ends_with($field, '_price') || str_ends_with($field, '_fixed')) {
                    $cells[] = Cell::fromValue((float) $value, $money);
                } elseif (is_numeric($value) && ! in_array($field, ['customer_code'], true)) {
                    $cells[] = Cell::fromValue((float) $value + 0, $cell);
                } else {
                    $cells[] = Cell::fromValue((string) $value, $cell);
                }
            }

            $writer->addRow(new Row($cells));
        }

        if ($rows === []) {
            $writer->addRow(Row::fromValues(['', 'No special price for this customer.'], $note));
        }
        }

        $writer->close();
    }

    /**
     * The customer's special price rows with the template's fields: branch, customer, the product's category,
     * sub-category, item and size limits, the route, drop-off type, minimum charges, dates and the ranges A–E.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(Customer $customer): array
    {
        $code = trim((string) $customer->code);

        if ($code === '') {
            return [];
        }

        $branches = Branch::query()->pluck('code', 'id');
        $products = Uom::query()->get()->keyBy('id');

        return collect(UomPriceRows::fromTiers(
            UomRateTier::query()->where('customer_code', $code)->with(['uom:id,name', 'location:id,name'])->get()
        ))->map(function (array $row) use ($customer, $code, $branches, $products): array {
            $uom = $products->get($row['uom_id']);
            $category = $uom?->category ?: Uom::MEASUREMENT;
            $branchCode = $row['branch_id'] ? $branches->get($row['branch_id']) : null;

            return $row + [
                'branch' => $branchCode ? 'O & G '.$branchCode : '',
                'customer_code' => $code,
                'customer_name' => (string) $customer->company_name,
                'category' => Uom::CATEGORIES[$category] ?? 'Measurement',
                'sub_category' => $category === Uom::LORRY ? 'Chartered Lorry' : (string) ($uom?->sub_category ?? ''),
                'item' => (string) ($uom?->base_item ?: $uom?->name ?? ''),
                'min_lwh' => $uom?->min_lwh,
                'max_lwh' => $uom?->max_lwh,
                'min_length' => $uom?->min_length,
                'max_length' => $uom?->max_length,
                'max_width' => $uom?->max_width,
                'max_height' => $uom?->max_height,
                'min_weight' => $uom?->min_weight,
                'max_weight' => $uom?->max_weight,
                'drop_off_location' => (string) ($row['location'] ?? ''),
                'drop_off_type_label' => DropOffType::tryFrom((string) $row['drop_off_type'])?->getLabel() ?? DropOffType::Default->getLabel(),
                'product_name' => (string) ($uom?->name ?? ''),
            ];
        })->sortBy([
            fn (array $a, array $b) => strcmp($a['category'], $b['category']),
            fn (array $a, array $b) => strcmp($a['product_name'], $b['product_name']),
            fn (array $a, array $b) => strcmp($a['drop_off_location'], $b['drop_off_location']),
        ])->values()->all();
    }

    /** Field of each column, in order: the template's columns, then the system's own. @return list<string> */
    private static function fields(bool $hasFixed): array
    {
        $fields = [
            'record_no', 'branch', 'customer_code', 'customer_name', 'category', 'sub_category', 'item',
            'min_lwh', 'max_lwh', 'min_length', 'max_length', 'max_width', 'max_height', 'min_weight', 'max_weight',
            'pickup_location', 'drop_off_location', 'drop_off_type_label',
            'pickup_min_charge', 'construction_min_charge', 'drop_off_min_charge', 'effective_from', 'expires_on',
        ];

        foreach (self::RANGES as $l) {
            array_push($fields, "range_{$l}_from", "range_{$l}_to", "range_{$l}_price");
        }

        $fields[] = 'extra_drop_charge';

        if ($hasFixed) {
            foreach (self::RANGES as $l) {
                $fields[] = "range_{$l}_fixed";
            }
        }

        $fields[] = 'product_name';
        $fields[] = 'source';

        return $fields;
    }

    /** The column titles (the template's, word for word, then the system's own). @return list<string> */
    private static function headers(bool $hasFixed): array
    {
        $titles = [
            'Record No.', 'Branch', 'Customer Code', 'Customer Name', 'Category', 'Sub-Category', 'Item',
            'Min L+W+H (CM)', 'Max L+W+H (CM)', 'Min Length, L (CM)', 'Max Length, L (CM)', 'Max Width, W (CM)', 'Max Height, H (CM)',
            'Min Weight (KG)', 'Max Weight (KG)', 'Pickup Location', 'Drop-Off Location', 'Drop-Off Type',
            'Pick Up Minimum Charge (RM)', 'Construction Site Drop Off Minimum Charge (RM)', 'Drop Off Minimum Charge (RM)',
            'Effective Date', 'Expiry Date',
        ];

        foreach (self::RANGES as $l) {
            $u = strtoupper($l);
            array_push($titles, "Quantity From {$u}", "Quantity To {$u}", "Price for This Range (RM) {$u}");
        }

        $titles[] = 'Extra Drop-Off Charge (RM)';

        if ($hasFixed) {
            foreach (self::RANGES as $l) {
                $titles[] = 'Fixed Charge (RM) '.strtoupper($l);
            }
        }

        $titles[] = 'Product (system name)';
        $titles[] = 'From';

        return $titles;
    }
}
