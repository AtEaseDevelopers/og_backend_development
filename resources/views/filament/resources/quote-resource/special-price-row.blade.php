{{-- the first row of the quotation list when it is of one customer (user, 2 Dec 2026): a new quotation filled with
     what the customer pays today --}}
<div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6" style="background: rgba(245, 158, 11, .08)">
    <div class="text-sm">
        <span class="font-semibold">{{ trim(($customer->code ? $customer->code.' — ' : '').$customer->company_name) }}</span>
        <span class="text-gray-500 dark:text-gray-400">· special prices</span>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        {{-- the customer's profile, on its Special price tab (user, 2 Dec 2026) --}}
        <x-filament::button tag="a" :href="\App\Filament\Resources\CustomerResource::specialPriceUrl($customer)" color="gray" size="xs" icon="heroicon-o-tag">
            View special price
        </x-filament::button>
        <x-filament::button tag="a" :href="$url" color="warning" size="xs" icon="heroicon-o-document-plus">
            Edit special price
        </x-filament::button>
    </div>
</div>
