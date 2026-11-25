{{-- Upload Delivery Order (user, 26 Nov 2026): one upload field. The customer's DO is read and Create order opens with
     what was found already filled in - nothing else on this page. --}}
<x-filament-panels::page class="fi-resource-list-records-page fi-resource-ocr-uploads ocr-page">
    <section class="ocr-upload-card" style="width:100%">
        <h2 class="ocr-card-title">Upload Delivery Order</h2>
        <p class="ocr-card-note">Upload the customer's Delivery Order. The system reads it and opens Create order with the customer, consignee, address, DO number and goods filled in, to check and save. PDF, JPG or PNG.</p>

        <label class="ocr-dropzone" x-data="{ name: '' }">
            <input type="file" wire:model="uploadFile" accept=".pdf,.jpg,.jpeg,.png" class="ocr-dropzone-input" x-on:change="name = $event.target.files[0]?.name || ''" />
            <div class="ocr-dropzone-inner">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5" />
                </svg>
                <span class="ocr-dropzone-title" x-text="name || 'Drop the Delivery Order here, or click to choose'">Drop the Delivery Order here, or click to choose</span>
                <span class="ocr-dropzone-sub">PDF, JPG or PNG up to 10 MB</span>
            </div>
        </label>
        @error('uploadFile')<div class="ow-field-error" style="color:#dc2626;font-size:.8rem;margin-top:.4rem">{{ $message }}</div>@enderror

        <div class="ocr-upload-actions">
            <button type="button" wire:click="processUpload" wire:loading.attr="disabled" wire:target="processUpload,uploadFile" class="ocr-btn ocr-btn-primary">
                <span wire:loading.remove wire:target="processUpload">Upload Delivery Order</span>
                <span wire:loading wire:target="processUpload">Reading the Delivery Order…</span>
            </button>
        </div>
    </section>
</x-filament-panels::page>
