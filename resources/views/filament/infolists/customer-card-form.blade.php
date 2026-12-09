{{-- a card of the customer page being edited in place (user, 9 Dec 2026): its form, Save and Cancel --}}
<form wire:submit="saveCard" class="cv-card-form">
    {{ $getLivewire()->cardForm }}

    <div style="display:flex;gap:.5rem;justify-content:flex-end;margin-top:1rem">
        <x-filament::button type="button" color="gray" size="sm" wire:click="cancelCard">Cancel</x-filament::button>
        <x-filament::button type="submit" size="sm">Save</x-filament::button>
    </div>
</form>
