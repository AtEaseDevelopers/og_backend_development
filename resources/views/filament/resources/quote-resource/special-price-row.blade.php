{{-- the first row of the quotation list when it is of one customer (user, 2 Dec 2026): a new quotation filled with
     what the customer pays today --}}
<div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6" style="background: rgba(245, 158, 11, .08)">
    <div class="text-sm">
        <span class="font-semibold">{{ trim(($customer->code ? $customer->code.' — ' : '').$customer->company_name) }}</span>
        <span class="text-gray-500 dark:text-gray-400">· special prices</span>
    </div>
    <x-filament::button tag="a" :href="$url" color="warning" size="xs" icon="heroicon-o-document-plus">
        Edit special price
    </x-filament::button>
</div>
