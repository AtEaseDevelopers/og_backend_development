<x-filament-panels::page>
    {{-- Roles & Permission (user, 13 Nov 2026): pick a role, then its actions as cards by module (10 Dec 2026; before: one table); saved with
         "Save permissions" at the top right --}}
    <style>
        .rp-note { font-size: .85rem; color: rgb(100 116 139); margin: -.5rem 0 0; }
        /* only the table scrolls, never the page (user, 13 Nov 2026): the table takes the height left under the title and
           the note, and the room the page keeps for the floating Top button is given back */
        .fi-main .fi-page:has(.rp-wrap) { padding-bottom: 0; }
        .rp-roles { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
        .rp-roles-label { font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: rgb(71 85 105); margin-right: .25rem; }
        .rp-role { padding: .3rem .8rem; border: 1px solid rgb(209 213 219); border-radius: .5rem; background: #fff; font-size: .86rem; font-weight: 600; color: rgb(55 65 81); line-height: 1.2; }
        .rp-role-on { background: rgb(var(--primary-600)); border-color: rgb(var(--primary-600)); color: #fff; }
        .rp-staff { display: block; font-weight: 400; font-size: .7rem; opacity: .75; }
        .rp-cardwrap { margin-top: .75rem; border: 1px solid rgb(229 231 235); border-radius: .75rem; background: #fff; padding: .25rem 1rem 1rem; }
        .rp-cgroup { margin: 1rem 0 .5rem; padding-bottom: .3rem; border-bottom: 1px solid rgb(229 231 235); font-weight: 700; font-size: .78rem; text-transform: uppercase; letter-spacing: .05em; color: rgb(51 65 85); }
        .rp-cards { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .9rem 1.5rem; }
        @media (max-width: 1100px) { .rp-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 700px) { .rp-cards { grid-template-columns: minmax(0, 1fr); } }
        .rp-card-title { font-weight: 600; font-size: .9rem; color: rgb(17 24 39); }
        .rp-card-note { font-size: .75rem; color: rgb(148 163 184); margin-bottom: .15rem; }
        .rp-line { display: flex; align-items: center; gap: .45rem; font-size: .86rem; color: rgb(55 65 81); cursor: pointer; padding: .12rem 0; }
        .rp-line input { width: 1.05rem; height: 1.05rem; flex: none; cursor: pointer; }
        .dark .rp-cardwrap, .dark .rp-role { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .dark .rp-cgroup { border-color: rgb(55 65 81); color: rgb(226 232 240); }
        .dark .rp-card-title { color: rgb(243 244 246); }
        .dark .rp-line, .dark .rp-role { color: rgb(209 213 219); }
        .dark .rp-role-on { background: rgb(var(--primary-600)); color: #fff; }
    </style>

    @php
        $roles = $this->roleNames();
        $counts = $this->staffCounts();
        $overrides = $this->overrideCount();
    @endphp

    <p class="rp-note">
        Pick a role, then tick an action to give it to everyone with that role; untick to take it away; then Save permissions. A Super Admin can always do everything.
        @if ($overrides > 0) {{ $overrides }} {{ $overrides === 1 ? 'user has' : 'users have' }} their own exceptions (Users → Permissions). @endif
    </p>

    {{-- cards, as on the user's own permissions (user, 10 Dec 2026): pick a role, then under each group a card per
         module with every action on its own tick box, and a card "Other actions" --}}
    @php
        $abilities = \App\Support\Permissions::ABILITIES;
        $groups = [];
        foreach (\App\Support\Permissions::MODULES as $module => $entry) {
            $groups[$entry['group']]['modules'][$module] = $entry;
        }
        foreach (\App\Support\Permissions::ACTIONS as $name => $entry) {
            $groups[$entry['group']]['actions'][$name] = $entry;
        }
    @endphp
    <div x-data="{ role: @js($roles[0] ?? '') }">
        <div class="rp-roles">
            <span class="rp-roles-label">Role</span>
            @foreach ($roles as $role)
                <button type="button" class="rp-role" x-on:click="role = @js($role)" x-bind:class="role === @js($role) ? 'rp-role-on' : ''">{{ $this->roleLabel($role) }}<span class="rp-staff">{{ $counts[$role] ?? 0 }} staff</span></button>
            @endforeach
        </div>
        @foreach ($roles as $role)
            <div class="rp-cardwrap" x-show="role === @js($role)" @if (! $loop->first) x-cloak @endif wire:key="rp-role-{{ $role }}">
                @foreach (\App\Support\Permissions::grouped() as $group => $ignored)
                    <div class="rp-cgroup">{{ $group }}</div>
                    <div class="rp-cards">
                        @foreach ($groups[$group]['modules'] ?? [] as $module => $entry)
                            <div class="rp-card">
                                <div class="rp-card-title">{{ $entry['label'] }}</div>
                                @if (filled($entry['note'] ?? null))<div class="rp-card-note">{{ $entry['note'] }}</div>@endif
                                @foreach ($abilities as $ability => $abilityLabel)
                                    @if (in_array($ability, $entry['abilities'], true))
                                        <label class="rp-line"><input type="checkbox" wire:model="matrix.{{ \App\Filament\Pages\RolesPermissionsPage::key($module.'.'.$ability) }}.{{ $role }}"><span>{{ $abilityLabel }} {{ mb_strtolower($entry['label']) }}</span></label>
                                    @endif
                                @endforeach
                            </div>
                        @endforeach
                        @if (! empty($groups[$group]['actions']))
                            <div class="rp-card">
                                <div class="rp-card-title">Other actions</div>
                                @foreach ($groups[$group]['actions'] as $name => $entry)
                                    <label class="rp-line"><input type="checkbox" wire:model="matrix.{{ \App\Filament\Pages\RolesPermissionsPage::key($name) }}.{{ $role }}"><span>{{ $entry['label'] }}</span></label>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>
</x-filament-panels::page>
