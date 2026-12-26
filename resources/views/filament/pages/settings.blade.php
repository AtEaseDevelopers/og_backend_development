<x-filament-panels::page>
    {{-- Settings (client's no. 26, via user 22 Dec 2026): everything on one page; no how-to text --}}
    <style>
        .og-set-tabs { display: flex; gap: .4rem; flex-wrap: wrap; }
        .og-set-tab { padding: .45rem .9rem; border-radius: .5rem; font-weight: 600; font-size: .875rem; border: 1px solid rgba(128, 128, 128, .35); }
        .og-set-tab.on { background: rgb(var(--primary-600)); border-color: rgb(var(--primary-600)); color: #fff; }
        /* the table scrolls inside its box, so the header row stays in view (user, 22 Dec 2026) */
        .og-set-wrap { overflow: auto; max-height: calc(100vh - 15rem); }
        .og-set thead th { position: sticky; top: 0; z-index: 2; background: #fff; box-shadow: inset 0 -1px 0 rgba(128, 128, 128, .35); }
        /* the section's own colour in dark mode */
        .dark .og-set thead th { background: #0f172a; }
        .og-set { width: 100%; border-collapse: collapse; font-size: .875rem; }
        .og-set th, .og-set td { padding: .45rem .6rem; text-align: left; border-bottom: 1px solid rgba(128, 128, 128, .25); vertical-align: middle; }
        .og-set th { font-weight: 600; white-space: nowrap; }
        .og-set .mid { text-align: center; }
        .og-set label { display: inline-flex; align-items: center; gap: .3rem; margin-right: .8rem; white-space: nowrap; }
        .og-set-num { width: 7rem; padding: .3rem .5rem; border-radius: .4rem; border: 1px solid rgba(128, 128, 128, .45); background: transparent; text-align: right; }
        .og-set-sel { padding: .3rem 1.8rem .3rem .5rem; border-radius: .4rem; border: 1px solid rgba(128, 128, 128, .45); background-color: transparent; }
        .dark .og-set-sel option { background: #18181b; }
        .og-set-pw { width: 13rem; max-width: 100%; padding: .3rem .5rem; border-radius: .4rem; border: 1px solid rgba(128, 128, 128, .45); background: transparent; }
        .og-set-sub { display: block; font-size: .75rem; opacity: .7; }
        .og-lock-cell { min-width: 4.6rem; padding: .3rem .5rem; border-radius: .4rem; font-weight: 600; font-size: .8rem; border: 1px solid rgba(128, 128, 128, .35); }
        /* eleven document types (client, 26 Dec 2026): headings on two lines, tighter cells and the row buttons one
           above the other, so the table needs no sideways scroll on a laptop */
        .og-set-locks th.mid { white-space: normal; line-height: 1.15; font-size: .78rem; }
        .og-set-locks th, .og-set-locks td { padding-left: .25rem; padding-right: .25rem; }
        .og-set-locks .og-lock-cell { min-width: 3.3rem; padding: .25rem .3rem; font-size: .76rem; }
        .og-set-locks .og-lock-all { display: flex; flex-direction: column; gap: .2rem; align-items: stretch; white-space: nowrap; }
        .og-lock-cell.closed { background: #dc2626; border-color: #dc2626; color: #fff; }
        .og-lock-cell.open { color: #16a34a; }
        .og-lock-cell[disabled] { opacity: .6; cursor: default; }
        .og-set-foot { display: flex; justify-content: flex-end; gap: .5rem; margin-top: .9rem; flex-wrap: wrap; align-items: center; }
    </style>

    <div class="og-set-tabs">
        @if ($this->mayOpen('numbering'))
            <button type="button" class="og-set-tab {{ $tab === 'numbering' ? 'on' : '' }}" wire:click="setTab('numbering')">Document Numbering</button>
        @endif
        @if ($this->mayOpen('lock'))
            <button type="button" class="og-set-tab {{ $tab === 'lock' ? 'on' : '' }}" wire:click="setTab('lock')">Period Lock</button>
        @endif
    </div>

    @if ($tab === 'numbering' && $this->mayOpen('numbering'))
        <x-filament::section>
            <div class="og-set-wrap">
                <table class="og-set">
                    <thead>
                        <tr><th>Document</th><th>Number method</th><th>Next number</th><th>Link to A/C</th><th>Sample</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($this->numberingRows() as $row)
                            <tr wire:key="num-{{ $row['type'] }}">
                                <td><strong>{{ $row['label'] }}</strong></td>
                                <td>
                                    @if ($row['fixed'])
                                        Month
                                    @else
                                        <label><input type="radio" value="number" wire:model.live="numbering.{{ $row['type'] }}.method"> Number</label>
                                        @if ($row['can_month'])
                                            <label><input type="radio" value="month" wire:model.live="numbering.{{ $row['type'] }}.method"> Month</label>
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    @forelse ($row['counters'] as $counter)
                                        <div style="display:flex;align-items:center;gap:.4rem;margin:.15rem 0">
                                            @if ($counter['label'] !== '')<span style="min-width:2rem">{{ $counter['label'] }}</span>@endif
                                            {{-- keyed in for a Credit Note and a Debit Note only (client, 25 Dec 2026); the others are shown --}}
                                            @if ($row['next_editable'])
                                                <input type="number" min="1" step="1" class="og-set-num" wire:model.live.debounce.400ms="nextNumbers.{{ $counter['input'] }}">
                                            @else
                                                <span>{{ $counter['next'] }}</span>
                                            @endif
                                        </div>
                                    @empty
                                        <span style="opacity:.6">{{ $row['fixed'] ? '—' : '1' }}</span>
                                    @endforelse
                                </td>
                                <td>
                                    @if ($row['linked'])
                                        <label><input type="radio" value="1" wire:model="numbering.{{ $row['type'] }}.link"> Yes</label>
                                        <label><input type="radio" value="0" wire:model="numbering.{{ $row['type'] }}.link"> No</label>
                                    @else
                                        <span style="opacity:.6">—</span>
                                    @endif
                                </td>
                                <td>
                                    {{ $row['sample'] }}
                                    @if ($row['sample_next'])
                                        <span class="og-set-sub">{{ $row['sample_next_label'] }}: {{ $row['sample_next'] }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="og-set-foot">
                <x-filament::button wire:click="saveNumbering">Save</x-filament::button>
            </div>
        </x-filament::section>
    @endif

    @if ($tab === 'lock' && $this->mayOpen('lock'))
        @php
            $maySoft = \App\Support\Permissions::allows('settings.period_lock');
            $mayHard = \App\Support\Permissions::allows('settings.hard_lock');
            $hardNow = \App\Support\PeriodLock::hardUntil(\App\Support\CurrentCompany::id());
        @endphp
        <x-filament::section>
            <div style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap">
                <strong>Hard lock until</strong>
                @if ($mayHard)
                    <select class="og-set-sel" wire:model="hardYear">
                        <option value="">Year</option>
                        @for ($y = now()->year; $y >= now()->year - 6; $y--)
                            <option value="{{ $y }}">{{ $y }}</option>
                        @endfor
                    </select>
                    <select class="og-set-sel" wire:model="hardMonth">
                        <option value="">Month</option>
                        @for ($m = 1; $m <= 12; $m++)
                            <option value="{{ sprintf('%02d', $m) }}">{{ \Illuminate\Support\Carbon::create(2000, $m, 1)->format('F') }}</option>
                        @endfor
                    </select>
                    @if ($this->hasHardPassword() && ! $hardChange)
                        {{-- set, moved or removed with her own password, apart from the sign-in one (client, 25 Dec 2026) --}}
                        <input type="password" class="og-set-pw" wire:model="hardPassword" placeholder="Hard lock password" aria-label="Hard lock password" autocomplete="off">
                        <x-filament::button color="gray" size="sm" wire:click="toggleHardChange">Change password</x-filament::button>
                        @if ($hardNow)
                            <x-filament::button color="gray" size="sm" wire:click="removeHardLock" wire:confirm="Every hard locked month opens again and shows on this page. Remove the hard lock?">Remove hard lock</x-filament::button>
                        @endif
                        <x-filament::button color="danger" size="sm" wire:click="saveHardLock" wire:confirm="Every month up to this one is closed for every document. Set the hard lock?">Set hard lock</x-filament::button>
                    @endif
                @else
                    <span>{{ $hardNow ? \Illuminate\Support\Carbon::parse($hardNow.'-01')->format('F Y') : '—' }}</span>
                @endif
            </div>
            @if ($mayHard && (! $this->hasHardPassword() || $hardChange))
                <div style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;margin-top:.7rem">
                    <strong>Hard lock password</strong>
                    @if ($this->hasHardPassword())
                        <input type="password" class="og-set-pw" wire:model="hardPassword" placeholder="Current hard lock password" aria-label="Current hard lock password" autocomplete="off">
                    @else
                        <input type="password" class="og-set-pw" wire:model="hardSignIn" placeholder="Your sign-in password" aria-label="Your sign-in password" autocomplete="off">
                    @endif
                    <input type="password" class="og-set-pw" wire:model="hardNew" placeholder="New hard lock password" aria-label="New hard lock password" autocomplete="new-password">
                    <input type="password" class="og-set-pw" wire:model="hardRepeat" placeholder="New password again" aria-label="New password again" autocomplete="new-password">
                    @if ($this->hasHardPassword())
                        <x-filament::button color="gray" size="sm" wire:click="toggleHardChange">Cancel</x-filament::button>
                    @endif
                    <x-filament::button size="sm" wire:click="saveHardPassword">Save password</x-filament::button>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section>
            <div class="og-set-wrap">
                <table class="og-set og-set-locks">
                    <thead>
                        <tr>
                            <th>Year</th><th>Month</th>
                            @foreach (\App\Support\PeriodLock::DOCUMENTS as $label)
                                <th class="mid">{{ $label }}</th>
                            @endforeach
                            @if ($maySoft)<th></th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_reverse($this->lockRows()) as $row)
                            <tr wire:key="lock-{{ $row['year'] }}-{{ $row['month'] }}">
                                <td>{{ $row['year'] }}</td>
                                <td>{{ $row['label'] }}</td>
                                @foreach ($row['cells'] as $document => $closed)
                                    <td class="mid">
                                        <button type="button" class="og-lock-cell {{ $closed ? 'closed' : 'open' }}" @disabled(! $maySoft)
                                            wire:click="toggleLock({{ $row['year'] }}, {{ $row['month'] }}, '{{ $document }}')">{{ $closed ? 'Close' : 'Open' }}</button>
                                    </td>
                                @endforeach
                                @if ($maySoft)
                                    <td><div class="og-lock-all">
                                        <x-filament::button color="gray" size="xs" wire:click="setMonth({{ $row['year'] }}, {{ $row['month'] }}, false)">Open all</x-filament::button>
                                        <x-filament::button color="danger" size="xs" wire:click="setMonth({{ $row['year'] }}, {{ $row['month'] }}, true)">Close all</x-filament::button>
                                    </div></td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
