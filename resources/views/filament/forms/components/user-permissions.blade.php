{{-- "Permissions (this user only)" on the user's edit page (user, 13 Nov 2026). Laid out as cards (user, 9 Dec 2026:
     the table was hard to read): under each group, a card per module that lists every action with its own tick box
     ("View quotations", "Create quotations"...), and a card "Other actions" for the group's single actions. Ticked =
     this user can do it. Each box starts at what the user's role gives; a box that differs from the role is this
     user's own exception and is outlined in orange. $roleGrants: permission => what the role gives. --}}
@php
    $path = $getStatePath();
    $abilities = \App\Support\Permissions::ABILITIES;
    $box = function (string $permission, string $label) use ($path, $roleGrants): string {
        $key = str_replace('.', '__', $permission);
        $role = ($roleGrants[$permission] ?? false) ? 'true' : 'false';

        return '<span class="up-box" x-data="{ on: $wire.$entangle(\''.$path.'.'.$key.'\'), role: '.$role.' }" x-bind:class="!! on !== role ? \'up-box-changed\' : \'\'"'
            .' x-bind:title="!! on !== role ? (on ? \'Allowed for this user only (the role cannot)\' : \'Removed for this user only (the role can)\') : \'As the role\'">'
            .'<input type="checkbox" x-model="on" aria-label="'.e($label).'"></span>';
    };
    $groups = [];
    foreach (\App\Support\Permissions::MODULES as $module => $entry) {
        $groups[$entry['group']]['modules'][$module] = $entry;
    }
    foreach (\App\Support\Permissions::ACTIONS as $name => $entry) {
        $groups[$entry['group']]['actions'][$name] = $entry;
    }
@endphp
<div class="up-wrap">
    @foreach (\App\Support\Permissions::grouped() as $group => $ignored)
        <div class="up-group">{{ $group }}</div>
        <div class="up-cards">
            @foreach ($groups[$group]['modules'] ?? [] as $module => $entry)
                <div class="up-card" wire:key="up-m-{{ $module }}">
                    <div class="up-card-title">{{ $entry['label'] }}</div>
                    @if (filled($entry['note'] ?? null))<div class="up-card-note">{{ $entry['note'] }}</div>@endif
                    @foreach ($abilities as $ability => $abilityLabel)
                        @if (in_array($ability, $entry['abilities'], true))
                            <label class="up-line">{!! $box($module.'.'.$ability, $entry['label'].': '.$abilityLabel) !!}<span>{{ $abilityLabel }} {{ mb_strtolower($entry['label']) }}</span></label>
                        @endif
                    @endforeach
                </div>
            @endforeach
            @if (! empty($groups[$group]['actions']))
                <div class="up-card" wire:key="up-a-{{ \Illuminate\Support\Str::slug($group) }}">
                    <div class="up-card-title">Other actions</div>
                    @foreach ($groups[$group]['actions'] as $name => $entry)
                        <label class="up-line" wire:key="up-a-{{ str_replace('.', '__', $name) }}">{!! $box($name, $entry['label']) !!}<span>{{ $entry['label'] }}</span></label>
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach
</div>
<p class="up-foot"><span class="up-box up-box-changed up-box-sample"><input type="checkbox" checked disabled></span> an orange box is different from the user's role (this user only). Put it back and it follows the role again.</p>

@once
    <style>
        .up-wrap { border: 1px solid rgb(229 231 235); border-radius: .75rem; background: #fff; padding: .25rem 1rem 1rem; }
        .up-group { margin: 1rem 0 .5rem; padding-bottom: .3rem; border-bottom: 1px solid rgb(229 231 235); font-weight: 700; font-size: .78rem; text-transform: uppercase; letter-spacing: .05em; color: rgb(51 65 85); }
        .up-cards { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .9rem 1.5rem; }
        @media (max-width: 1100px) { .up-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 700px) { .up-cards { grid-template-columns: minmax(0, 1fr); } }
        .up-card-title { font-weight: 600; font-size: .9rem; color: rgb(17 24 39); }
        .up-card-note { font-size: .75rem; color: rgb(148 163 184); margin-bottom: .15rem; }
        .up-line { display: flex; align-items: flex-start; gap: .35rem; font-size: .86rem; color: rgb(55 65 81); cursor: pointer; padding: .05rem 0; }
        .up-line > span:last-child { padding-top: .22rem; }
        .up-box { display: inline-flex; flex: none; padding: .15rem; border-radius: .4rem; border: 2px solid transparent; line-height: 0; }
        .up-box input { width: 1.05rem; height: 1.05rem; cursor: pointer; }
        .up-box-changed { border-color: rgb(249 115 22); background: rgb(255 247 237); }
        .up-box-sample { vertical-align: middle; margin-right: .25rem; }
        .up-box-sample input { cursor: default; }
        .up-foot { margin-top: .5rem; font-size: .8rem; color: rgb(100 116 139); }
        .dark .up-wrap { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .dark .up-group { border-color: rgb(55 65 81); color: rgb(226 232 240); }
        .dark .up-card-title { color: rgb(243 244 246); }
        .dark .up-line { color: rgb(209 213 219); }
        .dark .up-box-changed { background: rgb(249 115 22 / .15); }
    </style>
@endonce
