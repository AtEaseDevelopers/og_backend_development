<?php

namespace App\Filament\Resources\PaymentVoucherResource\Pages;

use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\PaymentVoucherResource;
use Filament\Resources\Pages\ListRecords;

class ListPaymentVouchers extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = PaymentVoucherResource::class;
}
