<x-filament-panels::page>
    {{-- The branch dashboard (user, 9 Dec 2026). A figure or a row is a link to the list it counts; nothing here acts. --}}
    <style>
        .ogd { --line: #e5e7eb; --soft: #f9fafb; --ink: #111827; --mute: #6b7280; --card: #fff; --accent: rgb(var(--primary-600)); font-size: 13px; color: var(--ink); margin-top: -12px; }
        .dark .ogd { --line: rgba(255,255,255,.1); --soft: rgba(255,255,255,.04); --ink: #f3f4f6; --mute: #9ca3af; --card: rgb(24 24 27); --accent: rgb(var(--primary-400)); }
        .ogd a { color: inherit; text-decoration: none; }
        .ogd-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--line); margin-bottom: 12px; }
        .ogd-tab { padding: 8px 14px; font-weight: 600; color: var(--mute); border-bottom: 2px solid transparent; margin-bottom: -1px; cursor: pointer; background: none; }
        .ogd-tab.on { color: var(--accent); border-bottom-color: var(--accent); }
        .ogd-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 12px; }
        .ogd-card { display: block; background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 12px 14px; }
        a.ogd-card:hover, a.ogd-row:hover { border-color: var(--accent); background: var(--soft); }
        .ogd-card .l { color: var(--mute); font-weight: 600; font-size: 12px; }
        .ogd-card .v { font-size: 24px; font-weight: 700; line-height: 1.25; margin: 2px 0; }
        .ogd-card .n { color: var(--accent); font-size: 12px; }
        .ogd-grid { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); gap: 12px; align-items: start; }
        .ogd-panel { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 12px 14px; }
        .ogd-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
        .ogd-head h3 { font-size: 14px; font-weight: 700; }
        .ogd-head span { color: var(--mute); font-size: 12px; }
        .ogd-pills { display: flex; gap: 6px; margin-bottom: 8px; }
        .ogd-pill { padding: 4px 10px; border-radius: 999px; border: 1px solid var(--line); font-weight: 600; font-size: 12px; color: var(--mute); cursor: pointer; background: none; }
        .ogd-pill.on { background: var(--accent); border-color: var(--accent); color: #fff; }
        .dark .ogd-pill.on { color: #111827; }
        .ogd-row { display: flex; align-items: center; gap: 10px; border: 1px solid var(--line); border-radius: 8px; padding: 7px 10px; margin-bottom: 6px; }
        .ogd-row .t { flex: 1; min-width: 0; }
        .ogd-row .t b { display: block; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ogd-row .t small { display: block; color: var(--mute); font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ogd-row .c { font-size: 16px; font-weight: 700; min-width: 28px; text-align: right; }
        .ogd-row .c.zero { color: var(--mute); font-weight: 600; }
        .ogd-row .a { color: var(--mute); }
        .ogd-foot { display: flex; justify-content: space-between; gap: 8px; color: var(--mute); font-size: 12px; margin-top: 4px; }
        .ogd-foot a { color: var(--accent); font-weight: 600; }
        .ogd-badge { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
        .ogd-badge.blue { background: #dbeafe; color: #1e40af; } .ogd-badge.green { background: #dcfce7; color: #166534; }
        .ogd-badge.amber { background: #fef3c7; color: #92400e; } .ogd-badge.gray { background: #f3f4f6; color: #374151; }
        .ogd { --blue: #2563eb; --amber: #d97706; --violet: #7c3aed; --green: #16a34a; --red: #dc2626; }
        .dark .ogd { --blue: #60a5fa; --amber: #fbbf24; --violet: #a78bfa; --green: #4ade80; --red: #f87171; }
        .ogd .blue { --tone: var(--blue); } .ogd .amber { --tone: var(--amber); } .ogd .violet { --tone: var(--violet); } .ogd .green { --tone: var(--green); } .ogd .red { --tone: var(--red); }
        .ogd-card { border-left: 4px solid var(--tone, var(--line)); }
        .ogd-card .v, .ogd-card .n { color: var(--tone, var(--ink)); }
        a.ogd-card:hover { border-color: var(--tone, var(--accent)); }
        .ogd-row .c:not(.zero) { color: var(--tone, var(--ink)); background: color-mix(in srgb, var(--tone, transparent) 14%, transparent); border-radius: 999px; padding: 1px 10px; min-width: 0; }
        .ogd-row .a { color: var(--tone, var(--mute)); }
        .ogd-pill.on { background: var(--tone, var(--accent)); border-color: var(--tone, var(--accent)); }
        .ogd-pill:not(.on) { color: var(--tone, var(--mute)); }
        .ogd-head h3 { display: flex; align-items: center; gap: 8px; }
        .ogd-head h3::before { content: ''; width: 4px; height: 14px; border-radius: 2px; background: var(--tone, var(--accent)); }
        .ogd-dot { width: 10px; height: 10px; border-radius: 999px; background: var(--tone); flex: none; }
        .ogd-row .t b i { font-style: normal; color: var(--tone, var(--ink)); }
        .ogd-foot a, .ogd-tab.on { color: var(--blue); } .ogd-tab.on { border-bottom-color: var(--blue); }
        .ogd-empty { color: var(--mute); padding: 14px 0; text-align: center; }
        @media (max-width: 1023px) { .ogd-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } .ogd-grid { grid-template-columns: minmax(0, 1fr); } }
    </style>

    <div class="ogd">
        @if ($billing)
            <div class="ogd-tabs" role="tablist">
                <button type="button" role="tab" wire:click="showTab('operations')" @class(['ogd-tab', 'on' => $tab === 'operations'])>Operations</button>
                <button type="button" role="tab" wire:click="showTab('billing')" @class(['ogd-tab', 'on' => $tab === 'billing'])>Billing &amp; accounts</button>
            </div>
        @endif

        <div class="ogd-cards">
            @php($tones = $tab === 'operations' ? ['amber', 'violet', 'blue', 'green'] : ['blue', 'green', 'red', 'amber'])
            @foreach ($cards as $i => $card)
                <{{ $card['url'] ? 'a' : 'div' }} @if ($card['url']) href="{{ $card['url'] }}" @endif class="ogd-card {{ $tones[$i] ?? '' }}">
                    <div class="l">{{ $card['label'] }}</div>
                    <div class="v">{{ $card['value'] }}</div>
                    <div class="n">{{ $card['note'] }}@if ($card['url']) →@endif</div>
                </{{ $card['url'] ? 'a' : 'div' }}>
            @endforeach
        </div>

        @if ($tab === 'operations')
            <div class="ogd-grid">
                <div class="ogd-panel">
                    @php($queueTones = ['dispatch' => 'blue', 'approvals' => 'amber', 'exceptions' => 'red'])
                    <div class="ogd-head {{ $queueTones[$queue] }}"><h3>Needs action</h3></div>
                    <div class="ogd-pills">
                        @foreach (['dispatch' => 'Dispatch', 'approvals' => 'Approvals', 'exceptions' => 'Exceptions'] as $key => $label)
                            <button type="button" wire:click="showQueue('{{ $key }}')" @class(['ogd-pill', $queueTones[$key], 'on' => $queue === $key])>{{ $label }} · {{ collect($queues[$key])->sum('count') }}</button>
                        @endforeach
                    </div>
                    @forelse ($queues[$queue] as $row)
                        <a href="{{ $row['url'] }}" class="ogd-row {{ $queueTones[$queue] }}">
                            <span class="t"><b>{{ $row['label'] }}</b><small>{{ $row['note'] }}</small></span>
                            <span @class(['c', 'zero' => ! $row['count']])>{{ $row['count'] }}</span>
                            <span class="a">→</span>
                        </a>
                    @empty
                        <div class="ogd-empty">Nothing here for your role.</div>
                    @endforelse
                    <div class="ogd-foot"><span>Oldest unresolved work first · Includes earlier dates</span></div>
                </div>

                <div class="ogd-panel">
                    <div class="ogd-head green"><h3>Today's jobs &amp; trips</h3><span>{{ $jobs['shown'] }} of {{ $jobs['total'] }}</span></div>
                    @forelse ($jobs['rows'] as $row)
                        <{{ $row['url'] ? 'a' : 'div' }} @if ($row['url']) href="{{ $row['url'] }}" @endif class="ogd-row">
                            <span class="t"><b>{{ $row['title'] }}</b><small>{{ $row['sub'] }}</small></span>
                            <span class="ogd-badge {{ $row['tone'] }}">{{ $row['state'] }}</span>
                        </{{ $row['url'] ? 'a' : 'div' }}>
                    @empty
                        <div class="ogd-empty">No jobs today yet.</div>
                    @endforelse
                    <div class="ogd-foot">
                        <span>{{ $jobs['ready'] }} {{ $jobs['ready'] === 1 ? 'lorry' : 'lorries' }} ready for assignment</span>
                        @if ($jobs['url'])<a href="{{ $jobs['url'] }}">View all jobs →</a>@endif
                    </div>
                </div>
            </div>
        @else
            <div class="ogd-grid">
                <div class="ogd-panel">
                    <div class="ogd-head red"><h3>Accounts follow-up</h3></div>
                    @foreach ($accounts as $row)
                        <a href="{{ $row['url'] }}" class="ogd-row red">
                            <span class="t"><b>{{ $row['label'] }}</b><small>{{ $row['note'] }}</small></span>
                            <span @class(['c', 'zero' => ! $row['count']])>{{ $row['count'] }}</span>
                            <span class="a">→</span>
                        </a>
                    @endforeach
                </div>

                <div class="ogd-panel">
                    <div class="ogd-head blue"><h3>Payment types</h3><span>{{ $month }}</span></div>
                    @foreach ($types as $i => $row)
                        <div class="ogd-row {{ ['green', 'amber', 'blue'][$i] ?? '' }}"><span class="ogd-dot"></span><span class="t"><b>{{ \Illuminate\Support\Str::before($row['label'], ' · ') }} · <i>{{ \Illuminate\Support\Str::after($row['label'], ' · ') }}</i></b><small>{{ $row['note'] }}</small></span></div>
                    @endforeach
                    <div class="ogd-foot"><span>Proforma invoices, drafts and cancelled documents are not counted</span></div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
