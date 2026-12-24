{{-- Upload Delivery Order (user, 26 Nov 2026): one upload field. The customer's DO is read and Create order opens with
     what was found already filled in - nothing else on this page.
     With PaddleOCR (user, 2 Dec 2026): a scan or a photo is read in about a minute while the page waits; then the page
     shows what was read beside the photo, with a box on the note written by hand - moved and read again when it is
     wrong - before Create order opens. --}}
<x-filament-panels::page class="fi-resource-list-records-page fi-resource-ocr-uploads ocr-page">
    <style>
        .ocr-page .ocr-review { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(18rem, .9fr); gap: 1rem; align-items: start; }
        @media (max-width: 900px) { .ocr-page .ocr-review { grid-template-columns: 1fr; } }
        .ocr-page .ocr-shot { position: relative; overflow: hidden; border: 1px solid rgb(209 213 219); border-radius: .5rem; background: #111; touch-action: none; user-select: none; line-height: 0; }
        .ocr-page .ocr-shot img { width: 100%; display: block; pointer-events: none; }
        /* the box: everything outside it is darkened by its own large shadow */
        .ocr-page .ocr-box { position: absolute; border: 2px solid rgb(22 163 74); box-shadow: 0 0 0 4000px rgb(0 0 0 / .45); cursor: move; }
        .ocr-page .ocr-box.is-editing { border-color: rgb(37 99 235); }
        .ocr-page .ocr-handle { position: absolute; width: 1.4rem; height: 1.4rem; border-radius: 999px; background: rgb(37 99 235); border: 2px solid #fff; }
        .ocr-page .ocr-handle[data-corner="nw"] { left: -.7rem; top: -.7rem; cursor: nwse-resize; }
        .ocr-page .ocr-handle[data-corner="ne"] { right: -.7rem; top: -.7rem; cursor: nesw-resize; }
        .ocr-page .ocr-handle[data-corner="sw"] { left: -.7rem; bottom: -.7rem; cursor: nesw-resize; }
        .ocr-page .ocr-handle[data-corner="se"] { right: -.7rem; bottom: -.7rem; cursor: nwse-resize; }
        .ocr-page .ocr-fields { display: grid; gap: .6rem; }
        .ocr-page .ocr-fields label { display: block; font-size: .72rem; font-weight: 600; color: rgb(100 116 139); margin-bottom: .15rem; }
        .ocr-page .ocr-fields input, .ocr-page .ocr-fields textarea { width: 100%; border: 1px solid rgb(209 213 219); border-radius: .45rem; padding: .4rem .55rem; font-size: .85rem; background: #fff; color: rgb(15 23 42); }
        .ocr-page .ocr-row2 { display: grid; grid-template-columns: 7rem 1fr; gap: .6rem; }
        .ocr-page .ocr-hand { border: 1px solid rgb(134 239 172); background: rgb(240 253 244); border-radius: .5rem; padding: .6rem .7rem; display: grid; gap: .5rem; }
        .dark .ocr-page .ocr-hand { background: rgb(20 83 45 / .25); }
        .ocr-page .ocr-waiting { display: flex; align-items: center; gap: .75rem; padding: 1.5rem 0 .9rem; font-weight: 600; }
        .ocr-page .ocr-bar { height: .6rem; border-radius: 999px; background: rgb(226 232 240); overflow: hidden; max-width: 40rem; }
        .ocr-page .ocr-bar-fill { height: 100%; border-radius: 999px; background: rgb(15 23 42); transition: width .5s linear; }
        .ocr-page .ocr-bar-note { font-size: .78rem; color: rgb(100 116 139); margin: .4rem 0 1rem; }
        .dark .ocr-page .ocr-bar { background: rgb(51 65 85); }
        .dark .ocr-page .ocr-bar-fill { background: rgb(226 232 240); }
        .ocr-page .ocr-spin { width: 1.4rem; height: 1.4rem; border-radius: 999px; border: 3px solid rgb(203 213 225); border-top-color: rgb(15 23 42); animation: ocr-spin 1s linear infinite; }
        @keyframes ocr-spin { to { transform: rotate(360deg); } }
    </style>

    @if ($readingId)
        <section class="ocr-upload-card" style="width:100%" wire:poll.3s="pollReading">
            <h2 class="ocr-card-title">Reading the Delivery Order</h2>
            {{-- a progress bar (user, 9 Dec 2026): the reading does not report how far it is, so the bar runs on the
                 time passed against the usual minute and waits near the end until the result is there --}}
            <div wire:ignore x-data="{
                    since: {{ (int) ($readingSince ?: time()) }} * 1000, usual: 60, now: Date.now(), timer: null,
                    init() { this.timer = setInterval(() => this.now = Date.now(), 500); },
                    destroy() { clearInterval(this.timer); },
                    get passed() { return Math.max(0, (this.now - this.since) / 1000); },
                    get percent() { return Math.min(95, Math.round(this.passed / this.usual * 95)); },
                    get left() { return Math.max(0, Math.ceil(this.usual - this.passed)); },
                }">
                <div class="ocr-waiting"><span class="ocr-spin"></span><span>This takes about a minute. The page shows the result by itself.</span></div>
                <div class="ocr-bar" role="progressbar" aria-label="Reading the delivery order" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="percent"><div class="ocr-bar-fill" x-bind:style="`width:${percent}%`"></div></div>
                <div class="ocr-bar-note"><span x-text="percent + '%'"></span> · <span x-text="left > 0 ? 'about ' + left + ' seconds left' : 'almost done, still reading'"></span></div>
            </div>
        </section>
    @elseif ($reviewId && $newParties !== [])
        {{-- a consignor / consignee that Master Data does not have (client, 24 Dec 2026): asked before Create order opens --}}
        <section class="ocr-upload-card" style="width:100%">
            <h2 class="ocr-card-title">Not in Master Data yet</h2>
            <p class="ocr-card-note">The Delivery Order names {{ count($newParties) === 1 ? 'a '.$newParties[0]['role'] : 'a consignor and a consignee' }} that Master Data does not have. Add {{ count($newParties) === 1 ? 'it' : 'them' }} to Master Data → Consignor / Consignee?</p>
            @foreach ($newParties as $party)
                <div style="margin:.6rem 0;padding:.7rem .9rem;border:1px solid rgb(226 232 240);border-radius:.6rem">
                    <div style="font-size:.72rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:rgb(100 116 139)">New {{ $party['role'] }}</div>
                    <div style="font-weight:700">{{ $party['name'] }}</div>
                    @if ($party['address'] !== '')<div style="font-size:.85rem;color:rgb(100 116 139)">{{ $party['address'] }}</div>@endif
                    @if ($party['phone'] !== '')<div style="font-size:.85rem;color:rgb(100 116 139)">{{ $party['phone'] }}</div>@endif
                </div>
            @endforeach
            <div style="display:flex;gap:.5rem;justify-content:flex-end;flex-wrap:wrap;margin-top:1rem">
                <button type="button" wire:click="cancelReview" class="ocr-btn ocr-btn-outline">Upload another</button>
                <button type="button" wire:click="answerNewParties(false)" wire:loading.attr="disabled" class="ocr-btn ocr-btn-outline">No, continue without adding</button>
                <button type="button" wire:click="answerNewParties(true)" wire:loading.attr="disabled" class="ocr-btn ocr-btn-primary">Yes, add and continue</button>
            </div>
        </section>
    @elseif ($reviewId)
        <section class="ocr-upload-card" style="width:100%">
            <h2 class="ocr-card-title">Check what was read</h2>
            <p class="ocr-card-note">Correct anything that is wrong, then open Create order. The green box is the note written by hand: move it over the quantity if it is in the wrong place.</p>

            <div class="ocr-review" wire:key="ocr-review-{{ $reviewId }}"
                 x-data="{
                    area: @js($reviewArea), editing: false, busy: false, drag: null,
                    style() { return `left:${this.area[0] * 100}%;top:${this.area[1] * 100}%;width:${this.area[2] * 100}%;height:${this.area[3] * 100}%`; },
                    start(event, corner) {
                        if (! this.editing) return;
                        const shot = this.$refs.shot.getBoundingClientRect();
                        this.drag = { corner, x: event.clientX, y: event.clientY, area: [...this.area], w: shot.width, h: shot.height };
                        event.target.setPointerCapture?.(event.pointerId);
                    },
                    move(event) {
                        if (! this.drag) return;
                        const d = this.drag, dx = (event.clientX - d.x) / d.w, dy = (event.clientY - d.y) / d.h;
                        let [x, y, w, h] = d.area;
                        const min = 0.04;
                        if (d.corner === 'move') { x = Math.min(Math.max(0, x + dx), 1 - w); y = Math.min(Math.max(0, y + dy), 1 - h); }
                        if (d.corner.includes('e')) w = Math.min(Math.max(min, w + dx), 1 - x);
                        if (d.corner.includes('s')) h = Math.min(Math.max(min, h + dy), 1 - y);
                        if (d.corner.includes('w')) { const nx = Math.min(Math.max(0, x + dx), x + w - min); w = w + (x - nx); x = nx; }
                        if (d.corner.includes('n')) { const ny = Math.min(Math.max(0, y + dy), y + h - min); h = h + (y - ny); y = ny; }
                        this.area = [x, y, w, h];
                    },
                    stop() { this.drag = null; },
                    // the piece inside the box, cut out of the photo here: only that piece is read again
                    crop() {
                        const img = this.$refs.img, canvas = document.createElement('canvas');
                        const [x, y, w, h] = this.area;
                        canvas.width = Math.max(1, Math.round(w * img.naturalWidth));
                        canvas.height = Math.max(1, Math.round(h * img.naturalHeight));
                        canvas.getContext('2d').drawImage(img, x * img.naturalWidth, y * img.naturalHeight, canvas.width, canvas.height, 0, 0, canvas.width, canvas.height);
                        return canvas.toDataURL('image/jpeg', 0.92);
                    },
                    async read() {
                        this.busy = true;
                        try { await $wire.readBox(this.crop(), this.area); } finally { this.busy = false; this.editing = false; }
                    },
                 }">
                <div>
                    <div class="ocr-shot" x-ref="shot" wire:ignore x-on:pointermove="move($event)" x-on:pointerup="stop()" x-on:pointercancel="stop()">
                        <img x-ref="img" src="{{ route('filament.admin.ocr-uploads.page', ['tenant' => \Filament\Facades\Filament::getTenant(), 'ocrUpload' => $reviewId]) }}" alt="The Delivery Order">
                        <div class="ocr-box" :class="editing && 'is-editing'" :style="style()" x-on:pointerdown.self="start($event, 'move')">
                            <template x-for="corner in ['nw', 'ne', 'sw', 'se']" :key="corner">
                                <span class="ocr-handle" x-show="editing" :data-corner="corner" x-on:pointerdown.stop="start($event, corner)"></span>
                            </template>
                        </div>
                    </div>
                    <div class="ocr-upload-actions" style="margin-top:.6rem;display:flex;gap:.5rem;flex-wrap:wrap">
                        <button type="button" class="ocr-btn ocr-btn-outline" x-show="! editing" x-on:click="editing = true">Change the box</button>
                        <button type="button" class="ocr-btn ocr-btn-primary" x-show="editing" x-on:click="read()" :disabled="busy">
                            <span x-show="! busy">Read inside the box</span><span x-show="busy">Reading…</span>
                        </button>
                        <button type="button" class="ocr-btn ocr-btn-outline" x-show="editing && ! busy" x-on:click="editing = false">Cancel</button>
                    </div>
                </div>

                <div class="ocr-fields">
                    <div><label>Customer (also the consignor)</label><input type="text" wire:model="review.customer_name"></div>
                    <div><label>Consignee</label><input type="text" wire:model="review.consignee_name"></div>
                    <div><label>Consignee phone</label><input type="text" wire:model="review.consignee_phone"></div>
                    <div><label>Delivery address</label><textarea rows="3" wire:model="review.address"></textarea></div>
                    <div><label>DO number</label><input type="text" wire:model="review.do_number"></div>
                    {{-- the rows of the DO's item table, one item a row (user, 19 Dec 2026); no table found: the note's
                         Quantity and Description, as before --}}
                    @if ($reviewItems !== [])
                    <div>
                        <label>Items ({{ count($reviewItems) }})</label>
                        @foreach ($reviewItems as $ri => $row)
                            <div wire:key="ocr-item-{{ $ri }}" style="display:flex;gap:.4rem;align-items:center;margin-top:.35rem">
                                <span style="flex:0 0 1.4rem;text-align:right;opacity:.7">{{ $ri + 1 }}</span>
                                <input type="text" wire:model="reviewItems.{{ $ri }}.item_name" aria-label="Item {{ $ri + 1 }} description" placeholder="Description" style="flex:1 1 auto;min-width:0">
                                <input type="text" inputmode="decimal" wire:model="reviewItems.{{ $ri }}.quantity" aria-label="Item {{ $ri + 1 }} quantity" placeholder="Qty" style="flex:0 0 4.5rem;width:4.5rem">
                                <button type="button" wire:click="removeReviewItem({{ $ri }})" class="ocr-btn ocr-btn-outline" title="Remove this item" aria-label="Remove item {{ $ri + 1 }}" style="flex:0 0 auto;padding:.3rem .55rem">✕</button>
                            </div>
                        @endforeach
                        <button type="button" wire:click="addReviewItem" class="ocr-btn ocr-btn-outline" style="margin-top:.45rem">+ Add item</button>
                    </div>
                    @endif
                    <div class="ocr-hand" @if ($reviewItems !== []) style="display:none" @endif>
                        <div class="ocr-row2">
                            <div><label>Quantity</label><input type="text" inputmode="decimal" wire:model="review.quantity"></div>
                            <div><label>Description (from the box)</label><input type="text" wire:model="review.note"></div>
                        </div>
                    </div>
                    <div class="ocr-upload-actions" style="display:flex;gap:.5rem;flex-wrap:wrap">
                        <button type="button" wire:click="openOrderFromReview" wire:loading.attr="disabled" class="ocr-btn ocr-btn-primary">Open Create order</button>
                        <button type="button" wire:click="cancelReview" class="ocr-btn ocr-btn-outline">Upload another</button>
                    </div>
                </div>
            </div>
        </section>
    @else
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
    @endif
</x-filament-panels::page>
