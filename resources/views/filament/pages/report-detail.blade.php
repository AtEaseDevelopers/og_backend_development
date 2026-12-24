<x-filament-panels::page>
    <div>
        <a href="{{ \App\Filament\Pages\ReportsHub::getUrl() }}" class="text-sm font-semibold text-primary-600 dark:text-primary-400">← All reports</a>
    </div>

    <x-filament::section>
        {{ $this->form }}
    </x-filament::section>

    @if ($summary = $this->closingSummary())
        @php [$unit, $plural] = $this->report === 'cod_closing' ? ['lorry', 'lorries'] : ['payment', 'payments']; @endphp
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: 0.75rem;">
            @foreach ($summary['groups'] as $group)
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <div class="text-sm text-gray-500 dark:text-gray-400">{{ $group['label'] }}</div>
                    <div class="text-xl font-semibold text-gray-950 dark:text-white">RM {{ number_format($group['amount'], 2) }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $group['count'] }} {{ $group['count'] === 1 ? $unit : $plural }}</div>
                </div>
            @endforeach
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ $this->report === 'cod_closing' ? 'Total received' : 'Total' }}</div>
                <div class="text-xl font-semibold text-gray-950 dark:text-white">RM {{ number_format($summary['total'], 2) }}</div>
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $summary['count'] }} {{ $summary['count'] === 1 ? $unit : $plural }}</div>
            </div>
        </div>
    @endif

    @if ($receipt = $this->totalReceipt())
        {{-- Daily Total Cash Receipt Report: its own three tables --}}
        <style>
            .tcr-title { font-weight: 600; margin: 1rem 0 .4rem; }
            .tcr-title:first-child { margin-top: 0; }
            .tcr { width: 100%; border-collapse: collapse; font-size: .875rem; }
            .tcr th, .tcr td { padding: .45rem .6rem; text-align: left; border-bottom: 1px solid rgba(128, 128, 128, .25); }
            .tcr th { font-weight: 600; }
            .tcr .num { text-align: right; white-space: nowrap; }
            .tcr .sum td { font-weight: 600; }
            .tcr .grand td { border-top: 2px solid currentColor; font-size: 1rem; }
            .tcr-wrap { overflow-x: auto; }
        </style>
        <x-filament::section>
            <div style="display: flex; justify-content: flex-end; gap: .5rem; margin-bottom: .5rem;">
                <x-filament::button color="gray" size="sm" wire:click="exportTotalReceiptCsv">Export CSV</x-filament::button>
                <x-filament::button size="sm" icon="heroicon-o-printer" tag="a" :href="$this->closingPdfUrl()" target="_blank">Print PDF</x-filament::button>
            </div>
            <div class="tcr-wrap">
                @include('reports.total-cash-receipt-tables', ['data' => $receipt])
            </div>
        </x-filament::section>
    @else
        @if ($this->report === 'cash_bill_closing')
            {{-- eleven columns (user, 25 Dec 2026): less space between them, so the table needs no sideways scroll --}}
            <style>
                .rd-closing .fi-ta-header-cell { padding-left: .375rem; padding-right: .375rem; }
                .rd-closing .fi-ta-cell .fi-ta-text { padding-left: .375rem; padding-right: .375rem; }
                .rd-closing .fi-ta-header-cell:first-child, .rd-closing .fi-ta-cell:first-child .fi-ta-text { padding-left: 1rem; }
                .rd-closing .fi-ta-header-cell:last-child, .rd-closing .fi-ta-cell:last-child .fi-ta-text { padding-right: 1rem; }
            </style>
        @endif
        <div @class(['rd-closing' => $this->report === 'cash_bill_closing'])>
            {{ $this->table }}
        </div>
    @endif
</x-filament-panels::page>
