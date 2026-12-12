{{-- Measurement / Item / Chartered Lorry view page (user, 10 Dec 2026): the details and the limits as cards on the
     left; the prices on the right. One Edit at the top (user, 12 Dec 2026): every card and the price rows are edited
     together and the layout stays - the price rows on the right in place of the price tables. --}}
<x-filament-panels::page
    @class([
        'fi-resource-view-record-page',
        'fi-resource-' . str_replace('/', '-', $this->getResource()::getSlug()),
        'fi-resource-record-' . $record->getKey(),
    ])
>
    @php $editingPrices = $this->editing; @endphp
    <style>
        .uom-view { display: grid; gap: 1.5rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
        @media (min-width: 1024px) { .uom-view.is-split { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
    </style>
    <div @class(['uom-view', 'is-split' => ! $editingPrices])>
        {{-- editing: the form has the two columns itself (cards | price rows) --}}
        <div wire:key="{{ $this->getId() }}.forms.{{ $this->getFormStatePath() }}">
            {{ $this->form }}
        </div>
        @unless ($editingPrices)
            <div>{{ $this->infolist }}</div>
        @endunless
    </div>
</x-filament-panels::page>
