{{-- the first row of the quotation list when it is of one customer (user, 2 Dec 2026): a new quotation filled with
     what the customer pays today --}}
<div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6" style="background: rgba(245, 158, 11, .08)">
    <div class="text-sm">
        <span class="font-semibold">{{ trim(($customer->code ? $customer->code.' — ' : '').$customer->company_name) }}</span>
        <span class="text-gray-500 dark:text-gray-400">· special prices</span>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        {{-- the PDF of the customer's special prices, in a new tab (user, 6 Dec 2026; it opened the customer's Special
             price tab, where Export special price (PDF) had to be pressed) --}}
        <x-filament::button tag="a" :href="route('filament.admin.customers.special-price.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'customer' => $customer->id])" target="_blank" rel="noopener" color="gray" size="xs" icon="heroicon-o-tag">
            View special price
        </x-filament::button>
        <x-filament::button tag="a" :href="$url" color="warning" size="xs" icon="heroicon-o-document-plus">
            Edit special price
        </x-filament::button>
    </div>
</div>
