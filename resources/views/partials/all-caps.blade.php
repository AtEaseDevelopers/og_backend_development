{{-- Everything in capitals (client, 26 Nov 2026: "all key in will be cap, include system word"): every label, heading,
     menu, filter, date and value is shown in capitals, and what is typed into a box is turned into capitals as it is
     typed (so it is saved that way). Left as typed: e-mail, password, web link and login boxes, and any box marked
     data-no-caps. Used by the admin panel (head render hook) and the customer portal layout. --}}
<style>
    body, body *:not(svg):not(path):not(code):not(pre) { text-transform: uppercase; }
    body input::placeholder, body textarea::placeholder { text-transform: uppercase; }
    /* left as typed */
    body input[type="email"], body input[type="password"], body input[type="url"],
    body [data-no-caps], body [data-no-caps] * { text-transform: none !important; }
    /* sign-in boxes are shown exactly as typed (user, 28 Nov 2026: a small-letter Staff ID and a revealed password
       looked capital): the Staff ID / username, and a password also while it is revealed (then it is a text box) */
    body input[id*="login" i], body input[name*="login" i], body input[autocomplete="username"],
    body input[id*="password" i], body input[name*="password" i], body input[autocomplete*="password"],
    body .fi-simple-layout input { text-transform: none !important; }
</style>
<script>
    (() => {
        if (window.ogAllCapsReady) return;
        window.ogAllCapsReady = true;

        const SKIP = /email|e-mail|password|passwd|url|link|website|maps|token|login|username|search_query/i;

        const eligible = (el) => {
            // nothing on a sign-in / password page is changed
            if (! el || el.readOnly || el.disabled || el.closest('[data-no-caps], .fi-simple-layout')) return false;
            if (el.tagName === 'TEXTAREA') return ! SKIP.test([el.name, el.id, el.getAttribute('wire:model'), el.getAttribute('wire:model.live'), el.getAttribute('wire:model.blur'), el.getAttribute('autocomplete')].join(' '));
            if (el.tagName !== 'INPUT') return false;
            if (! ['text', 'search', 'tel', ''].includes((el.getAttribute('type') || '').toLowerCase())) return false;

            const hints = [el.name, el.id, el.getAttribute('autocomplete'), el.getAttribute('inputmode') === 'email' ? 'email' : ''];
            for (const attr of el.getAttributeNames()) {
                if (attr.startsWith('wire:model') || attr.startsWith('x-model')) hints.push(el.getAttribute(attr));
            }

            return ! SKIP.test(hints.join(' '));
        };

        // runs before Livewire / Alpine read the box (capture phase), so the capitals are what they save
        document.addEventListener('input', (event) => {
            const el = event.target;
            if (event.isComposing || ! eligible(el)) return;

            const upper = el.value.toUpperCase();
            if (upper === el.value) return;

            const start = el.selectionStart;
            const end = el.selectionEnd;
            el.value = upper;
            try { el.setSelectionRange(start, end); } catch (e) {}
        }, true);
    })();
    // A number box does not change when the mouse wheel turns over it (client, 23 Dec 2026: an amount changed by
    // itself while the page was scrolled): the box lets go of the cursor, so the wheel scrolls the page instead.
    document.addEventListener('wheel', (e) => { const el = document.activeElement; if (el && el.type === 'number' && el.contains(e.target)) el.blur(); }, { passive: true, capture: true });
</script>
