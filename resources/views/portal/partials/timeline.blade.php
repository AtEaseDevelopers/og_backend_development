{{-- The progress of a consignment as steps (user, 3 Dec 2026: like a shopping site's order - every step in a row with
     its picture, joined by a line, the one it is on now standing out, and under them what happened at each step, the
     newest first). $timeline is PortalDeliveryView::timeline(). $part: 'progress' (the steps) or 'history' (Tracking
     details, the last section of a page - user, 19 Dec 2026); both when not given. --}}
@php
    $part ??= null;
    $icons = [
        'order' => '<path stroke-linecap="round" stroke-linejoin="round" d="M7 3h10a1 1 0 0 1 1 1v16l-3-2-3 2-3-2-3 2V4a1 1 0 0 1 1-1ZM9 8h6M9 12h6"/>',
        'issued' => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 8l9-5 9 5v8l-9 5-9-5zM3 8l9 5 9-5M12 13v8"/>',
        'assigned' => '<path stroke-linecap="round" stroke-linejoin="round" d="M2 7h11v9H2zM13 10h4l4 3v3h-8zM6.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM17 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z"/>',
        'transit' => '<path stroke-linecap="round" stroke-linejoin="round" d="M12 21s7-6.1 7-11a7 7 0 1 0-14 0c0 4.9 7 11 7 11Z"/><circle cx="12" cy="10" r="2.5"/>',
        'delivered' => '<path stroke-linecap="round" stroke-linejoin="round" d="m5 12.5 4.5 4.5L19 7.5"/>',
        'failed' => '<path stroke-linecap="round" stroke-linejoin="round" d="M12 8v5M12 16.5h.01M10.3 3.9 2.4 17.5A2 2 0 0 0 4.1 20.5h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>',
    ];
    $history = collect($timeline)->filter(fn ($step) => $step['done'])->reverse()->values();
    // Progress shows four stages only (client, 24 Dec 2026): Order confirmed, Lorry assigned, On the way, Delivered.
    // "Consignment ready" stays in Tracking details; the stage it is on now is the last of the four that is reached.
    $stages = collect($timeline)->reject(fn ($step) => $step['key'] === 'issued')->values();
    $now = $stages->keys()->last(fn ($n) => $stages[$n]['done']);
@endphp
<style>
    .og-steps { display: flex; align-items: flex-start; margin: .25rem 0 0; padding: 0; list-style: none; }
    .og-step { flex: 1 1 0; min-width: 0; text-align: center; position: relative; padding: 0 .35rem; }
    /* the line to the step before */
    .og-step::before { content: ''; position: absolute; top: 1.35rem; right: 50%; width: 100%; height: 3px; background: var(--line); z-index: 0; }
    .og-step:first-child::before { display: none; }
    .og-step.is-done::before { background: #16a34a; }
    .og-step.is-failed::before { background: #dc2626; }
    /* an arrow on the line, halfway between two steps, pointing to the next one (client, 24 Dec 2026) */
    .og-step::after { content: ''; position: absolute; top: calc(1.35rem + 1.5px - 8px); left: -6px; border: 8px solid transparent; border-right: 0; border-left: 12px solid #98a2b3; z-index: 1; }
    .og-step:first-child::after { display: none; }
    .og-step.is-done::after { border-left-color: #16a34a; }
    .og-step.is-failed::after { border-left-color: #dc2626; }
    .og-step-dot { position: relative; z-index: 1; width: 2.75rem; height: 2.75rem; margin: 0 auto .5rem; border-radius: 999px; border: 3px solid var(--line); background: #fff; color: #98a2b3; display: grid; place-items: center; }
    .og-step-dot svg { width: 1.3rem; height: 1.3rem; }
    .og-step.is-done .og-step-dot { border-color: #16a34a; color: #16a34a; }
    .og-step.is-current .og-step-dot { background: #16a34a; color: #fff; box-shadow: 0 0 0 5px rgba(22,163,74,.18); }
    .og-step.is-failed .og-step-dot { border-color: #dc2626; background: #dc2626; color: #fff; box-shadow: 0 0 0 5px rgba(220,38,38,.16); }
    .og-step-label { font-weight: 700; font-size: .88rem; color: #98a2b3; }
    .og-step.is-done .og-step-label { color: var(--ink); }
    .og-step.is-failed .og-step-label { color: #b91c1c; }
    .og-step-at { color: var(--muted); font-size: .76rem; margin-top: .15rem; }
    .og-step-now { display: inline-block; margin-top: .3rem; padding: .1rem .5rem; border-radius: 999px; background: #dcfce7; color: #166534; font-size: .7rem; font-weight: 700; }
    .og-step.is-failed .og-step-now { background: #fee2e2; color: #991b1b; }
    /* on a phone the steps stand under each other, the line down the left */
    @media (max-width: 640px) {
        .og-steps { flex-direction: column; gap: 1rem; }
        .og-step { display: grid; grid-template-columns: 2.75rem 1fr; gap: 0 .75rem; text-align: left; padding: 0; align-items: center; }
        .og-step-dot { margin: 0; grid-row: span 3; }
        .og-step::before { top: auto; bottom: 100%; left: 1.3rem; right: auto; width: 3px; height: 1rem; }
        /* the arrow points down, onto the step */
        .og-step::after { top: auto; bottom: 100%; left: calc(1.3rem + 1.5px - 7px); border: 7px solid transparent; border-bottom: 0; border-top: 10px solid #98a2b3; }
        .og-step.is-done::after { border-left-color: transparent; border-top-color: #16a34a; }
        .og-step.is-failed::after { border-left-color: transparent; border-top-color: #dc2626; }
    }
    /* Tracking details as a parcel tracker shows them (user, 19 Dec 2026): the date and time on the left, a dot on a
       line down the middle, what happened on the right; the newest on top */
    .og-history { list-style: none; margin: 0; padding: 0; }
    .og-history li { display: grid; grid-template-columns: 6.25rem 1.5rem 1fr; gap: 0 .5rem; }
    .og-history-at { text-align: right; color: var(--muted); font-size: .76rem; line-height: 1.35; padding-top: .1rem; }
    .og-history-at b { display: block; color: var(--ink); font-size: .8rem; }
    .og-history-rail { position: relative; }
    .og-history-rail::before { content: ''; position: absolute; left: 50%; top: .3rem; width: .7rem; height: .7rem; margin-left: -.35rem; border-radius: 999px; background: #475467; z-index: 1; }
    .og-history-rail::after { content: ''; position: absolute; left: 50%; top: .3rem; bottom: -.3rem; width: 2px; margin-left: -1px; background: var(--line); }
    .og-history li:last-child .og-history-rail::after { display: none; }
    .og-history li:first-child .og-history-rail::before { background: #16a34a; box-shadow: 0 0 0 4px rgba(22,163,74,.18); }
    .og-history li.is-failed .og-history-rail::before { background: #dc2626; box-shadow: 0 0 0 4px rgba(220,38,38,.16); }
    .og-history-what { padding-bottom: 1.25rem; min-width: 0; }
    .og-history li:last-child .og-history-what { padding-bottom: 0; }
    .og-history-what strong { display: block; font-size: .9rem; }
    .og-history li:first-child .og-history-what strong { color: #166534; }
    .og-history li.is-failed .og-history-what strong { color: #b91c1c; }
    .og-history-what div { color: var(--muted); font-size: .8rem; margin-top: .1rem; }
    @media (max-width: 640px) { .og-history li { grid-template-columns: 4.75rem 1.25rem 1fr; } }
</style>
@if ($part !== 'history')
<div class="card">
    <h3>Progress</h3>
    <ol class="og-steps">
        @foreach ($stages as $step)
            @php $step['current'] = $loop->index === $now; @endphp
            <li @class(['og-step', 'is-done' => $step['done'], 'is-current' => $step['current'], 'is-failed' => $step['failed']])>
                <div class="og-step-dot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">{!! $icons[$step['key']] ?? $icons['order'] !!}</svg></div>
                <div class="og-step-label">{{ $step['label'] }}</div>
                @if ($step['at'])<div class="og-step-at">{{ $step['at'] }}</div>@endif
                @if ($step['current'])<div><span class="og-step-now">{{ $step['failed'] ? 'Needs attention' : ($loop->last ? 'Completed' : 'Current step') }}</span></div>@endif
            </li>
        @endforeach
    </ol>
</div>
@endif

@if ($part !== 'progress')
<div class="card">
    <h3>Tracking details</h3>
    <ul class="og-history">
        @foreach ($history as $step)
            @php [$day, $time] = array_pad(explode(', ', (string) $step['at'], 2), 2, null); @endphp
            <li @class(['is-failed' => $step['failed']])>
                <div class="og-history-at">@if ($step['at'])<b>{{ $day }}</b>{{ $time }}@endif</div>
                <div class="og-history-rail"></div>
                <div class="og-history-what">
                    <strong>{{ $step['label'] }}</strong>
                    @if ($step['detail'])<div>{{ $step['detail'] }}</div>@endif
                </div>
            </li>
        @endforeach
    </ul>
    @php $next = collect($timeline)->first(fn ($step) => ! $step['done']); @endphp
    @if ($next)
        <p class="muted" style="margin:1rem 0 0;font-size:.88rem"><strong>Next:</strong> {{ $next['detail'] }}</p>
    @endif
</div>
@endif
