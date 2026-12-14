{{-- what a submitted order edit changes, field by field (client, 15 Dec 2026): the old value struck out, the new one
     beside it. $changes: list of ['label', 'from', 'to'] (App\Support\OrderEditDiff). --}}
@if (! empty($changes))
    <table style="border-collapse:collapse;font-size:.8rem;line-height:1.35;width:100%">
        @foreach ($changes as $change)
            <tr>
                <td style="padding:.15rem .7rem .15rem 0;font-weight:700;white-space:nowrap;vertical-align:top">{{ $change['label'] ?? '' }}</td>
                <td style="padding:.15rem 0;vertical-align:top">
                    <span style="text-decoration:line-through;opacity:.6">{{ $change['from'] ?? '—' }}</span>
                    <span style="opacity:.6">→</span>
                    <span style="font-weight:700;background:rgb(254 249 195);color:rgb(15 23 42);padding:0 .25rem;border-radius:.2rem">{{ $change['to'] ?? '—' }}</span>
                </td>
            </tr>
        @endforeach
    </table>
@endif
