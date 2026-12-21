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

    <div>
        {{ $this->table }}
    </div>
</x-filament-panels::page>
