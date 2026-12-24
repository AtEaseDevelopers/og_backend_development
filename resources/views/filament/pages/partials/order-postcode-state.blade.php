{{-- Postcode and State under an address box of the order form (user, 19 Dec 2026: every address field has them).
     Entry boxes: on save they are added to the end of the address ("..., 43000 Selangor"), as the customer portal does. --}}
<div class="ow-pic-extra-row">
    <input type="text" inputmode="numeric" maxlength="10" wire:model="{{ $model }}{{ $prefix }}postcode" class="ow-input" style="flex:0 0 7.5rem;width:7.5rem" placeholder="Postcode" aria-label="Postcode" autocomplete="off" @disabled($off ?? false)>
    {{-- the City between them (client, 23 Dec 2026); the City box is the wide one, the State list the narrow one (user, 25 Dec 2026) --}}
    <input type="text" maxlength="100" wire:model="{{ $model }}{{ $prefix }}city" class="ow-input" style="flex:2 1 10rem;width:auto;min-width:0" placeholder="City" aria-label="City" autocomplete="off" @disabled($off ?? false)>
    <select wire:model="{{ $model }}{{ $prefix }}state" class="ow-select" style="flex:1 1 10rem;width:auto;min-width:0;max-width:15.5rem" aria-label="State" @disabled($off ?? false)>
        <option value="">— State —</option>
        @foreach (\App\Support\MalaysiaStates::ALL as $stateName)
            <option value="{{ $stateName }}">{{ $stateName }}</option>
        @endforeach
    </select>
</div>
