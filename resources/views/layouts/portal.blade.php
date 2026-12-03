<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Customer Portal') — O&G Transport</title>
    <link rel="icon" href="{{ asset('images/logo-og-circle.png') }}" type="image/png">
    <style>
        /* The look of the client's design document "O&G Customer Portal UI - Light" (user, 3 Dec 2026): a top bar, the
           menu on the left, white cards on a light grey page, the brown-orange accent, status pills. */
        :root {
            --ink: #1e2433;
            --muted: #667085;
            --surface: #f4f5f7;
            --accent: #a8480a;
            --accent-soft: #fdeee4;
            --line: #e4e7ec;
            --brand: #c8102e;
        }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: "Segoe UI", Verdana, "Helvetica Neue", sans-serif; background: var(--surface); color: var(--ink); min-height: 100vh; }
        .pt-top { position: sticky; top: 0; z-index: 30; display: flex; align-items: center; gap: 1rem; padding: .7rem 1.5rem; background: #fff; border-bottom: 1px solid var(--line); }
        .pt-brand { display: flex; align-items: center; gap: .9rem; text-decoration: none; color: var(--ink); }
        .pt-brand img { height: 2.4rem; width: auto; object-fit: contain; }
        .pt-brand-text { padding-left: .9rem; border-left: 1px solid var(--line); line-height: 1.2; }
        .pt-brand-text strong { display: block; font-size: 1.1rem; }
        .pt-brand-text span { font-size: .78rem; color: var(--muted); }
        .pt-account { margin-left: auto; position: relative; }
        .pt-account > summary { list-style: none; display: flex; align-items: center; gap: .65rem; cursor: pointer; padding: .25rem .4rem; border-radius: .5rem; }
        .pt-account > summary::-webkit-details-marker { display: none; }
        .pt-account > summary:hover { background: var(--surface); }
        .pt-avatar { width: 2.1rem; height: 2.1rem; border-radius: 999px; background: var(--accent-soft); color: var(--accent); display: grid; place-items: center; font-weight: 700; font-size: .8rem; flex: none; }
        .pt-account-name { line-height: 1.2; text-align: left; max-width: 14rem; }
        .pt-account-name strong { display: block; font-size: .88rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pt-account-name span { font-size: .74rem; color: var(--muted); }
        .pt-account-menu { position: absolute; right: 0; top: calc(100% + .4rem); min-width: 13rem; background: #fff; border: 1px solid var(--line); border-radius: .6rem; box-shadow: 0 12px 30px rgba(16,24,40,.12); padding: .35rem; display: grid; }
        .pt-account-menu a, .pt-account-menu button { display: block; width: 100%; text-align: left; background: none; border: 0; color: var(--ink); padding: .55rem .7rem; border-radius: .4rem; font-size: .88rem; font-weight: 500; text-decoration: none; cursor: pointer; }
        .pt-account-menu a:hover, .pt-account-menu button:hover { background: var(--surface); }
        .pt-shell { display: flex; align-items: stretch; min-height: calc(100vh - 3.9rem); }
        .pt-side { flex: none; width: 12.5rem; background: #fff; border-right: 1px solid var(--line); padding: 1.1rem .8rem; display: flex; flex-direction: column; gap: .3rem; position: sticky; top: 3.9rem; height: calc(100vh - 3.9rem); overflow-y: auto; }
        .pt-side a { display: flex; align-items: center; gap: .8rem; padding: .7rem .8rem; border-radius: .55rem; color: var(--muted); text-decoration: none; font-size: .9rem; line-height: 1.25; }
        .pt-side a:hover { background: var(--surface); color: var(--ink); }
        .pt-side a.active { background: var(--accent-soft); color: var(--accent); font-weight: 700; }
        .pt-side svg { width: 1.25rem; height: 1.25rem; flex: none; }
        .pt-side .pt-help { margin-top: auto; border-top: 1px solid var(--line); border-radius: 0; padding-top: 1rem; }
        .pt-main { flex: 1; min-width: 0; padding: 1.6rem 1.9rem 5rem; }
        /* signed out (login, register, reset) and choosing a company: no menu, the page in the middle */
        .pt-main.pt-guest { max-width: 46rem; margin: 0 auto; }
        /* a signed-out page that shows more than a form (the tracking page) */
        .pt-main.pt-guest.pt-wide { max-width: 64rem; }
        /* the content takes the whole width beside the menu, whatever the screen (user, 3 Dec 2026: it stopped at
           1180px and left the right side empty) */
        .wrap { max-width: none; }
        @media (max-width: 860px) {
            .pt-shell { flex-direction: column; }
            .pt-side { width: auto; height: auto; position: static; flex-direction: row; overflow-x: auto; padding: .5rem .75rem; border-right: 0; border-bottom: 1px solid var(--line); }
            .pt-side a { white-space: nowrap; padding: .5rem .7rem; }
            .pt-side .pt-help { margin-top: 0; margin-left: auto; border-top: 0; padding-top: .5rem; }
            .pt-main { padding: 1.1rem 1rem 5rem; }
            .pt-account-name { display: none; }
            .pt-brand-text span { display: none; }
        }
        /* a page's title with its line of explanation, and its button at the right */
        .page-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; margin-bottom: 1.1rem; }
        .page-head h1 { margin: 0 0 .3rem; }
        .page-sub { margin: 0; color: var(--muted); font-size: .95rem; }
        .back-link { display: inline-block; margin-bottom: .6rem; font-weight: 700; font-size: .88rem; text-decoration: none; }
        /* a remove button: a red button with a rubbish bin (user, 1 Dec 2026) */
        .btn.bin, button.bin { display: inline-flex; align-items: center; justify-content: center; gap: .35rem; background: #dc2626; color: #fff; border: 1px solid #dc2626; padding: .3rem .55rem; font-size: .8rem; line-height: 1; }
        .btn.bin:hover, button.bin:hover { background: #b91c1c; border-color: #b91c1c; }
        .btn.bin svg, button.bin svg { width: 1rem; height: 1rem; flex: none; }
        a { color: var(--accent); }
        .btn, button { display: inline-block; background: var(--accent); color: white; border: 1px solid var(--accent); padding: .65rem 1.15rem; border-radius: .5rem; cursor: pointer; font-weight: 700; font-size: .92rem; text-decoration: none; font-family: inherit; }
        .btn:hover, button:hover { filter: brightness(.94); }
        .btn.secondary, button.secondary { background: #fff; color: var(--ink); border: 1px solid var(--line); }
        .btn.small, button.small { padding: .3rem .65rem; font-size: .8rem; }
        .btn.danger, button.danger { background: transparent; color: #b91c1c; border: 1px solid #fca5a5; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: .75rem; padding: 1.25rem; margin-bottom: 1rem; }
        /* a card that is only a table: the table reaches its edges, as in the design */
        .card.card-table { padding: 0; overflow: hidden; }
        .card.card-table th:first-child, .card.card-table td:first-child { padding-left: 1.25rem; }
        .card.card-table th:last-child, .card.card-table td:last-child { padding-right: 1.25rem; }
        .card.card-table tr:last-child td { border-bottom: 0; }
        .card.card-table .og-table-tools { margin: .8rem 1.25rem; }
        .card.card-table .pagination { margin: .8rem 1.25rem; }
        .list-foot { color: var(--muted); font-size: .85rem; margin: 0 0 1rem; display: flex; justify-content: space-between; align-items: center; gap: .75rem 1rem; flex-wrap: wrap; }
        /* the pager of a list: Previous, the page, Next - on one line (user, 3 Dec 2026) */
        .pager { display: flex; align-items: center; gap: .5rem; margin-left: auto; }
        .pager-btn { display: inline-block; padding: .4rem .8rem; border: 1px solid var(--line); border-radius: .5rem; background: #fff; color: var(--ink); font-weight: 700; font-size: .85rem; text-decoration: none; white-space: nowrap; }
        a.pager-btn:hover { border-color: var(--accent); color: var(--accent); }
        .pager-btn.is-off { color: #b8bec9; background: transparent; }
        .pager-now { color: var(--muted); font-size: .85rem; white-space: nowrap; }
        /* a list of Laravel's own pager, should a page still use one: never bullets */
        ul.pagination, .pagination ul { list-style: none; display: flex; gap: .5rem; padding: 0; margin: 0; }
        .card h3 { margin-top: 0; }
        label { display: block; font-size: .85rem; color: var(--muted); margin-bottom: .35rem; }
        input, select, textarea { width: 100%; padding: .65rem .75rem; border: 1px solid #d0d5dd; border-radius: .5rem; margin-bottom: .9rem; box-sizing: border-box; background: white; font: inherit; color: var(--ink); }
        input:focus, select:focus, textarea:focus { outline: 2px solid var(--accent-soft); border-color: var(--accent); }
        input[type=checkbox], input[type=radio] { width: auto; margin: 0 .4rem 0 0; padding: 0; border: 0; }
        .og-radios { display: flex; flex-direction: column; gap: .35rem; max-width: 28rem; }
        .og-radio { display: flex !important; align-items: center; gap: .5rem; margin: 0; color: var(--ink); cursor: pointer; }
        .og-order { margin-bottom: .25rem; }
        .og-order.og-order-multi { border: 2px solid var(--og-order-color, #2563eb); border-radius: .85rem; padding: .9rem 1rem .2rem; margin-bottom: 1.15rem; background: color-mix(in srgb, var(--og-order-color, #2563eb) 7%, #fff); }
        .og-order-head { display: none; justify-content: space-between; align-items: center; gap: .75rem; flex-wrap: wrap; margin-bottom: .75rem; color: var(--og-order-color, #2563eb); font-weight: 700; }
        .og-order.og-order-multi .og-order-head { display: flex; }
        .og-order-head strong { display: inline-flex; align-items: center; gap: .45rem; font-size: 1rem; color: inherit; }
        .og-order-dot { width: .7rem; height: .7rem; border-radius: 50%; background: var(--og-order-color, #2563eb); display: inline-block; }
        .og-cust-grid { display: grid; grid-template-columns: minmax(200px, 1fr) minmax(220px, 1.6fr); gap: 0 1rem; align-items: start; }
        .og-cust-grid .og-field-billing textarea { min-height: 4.4rem; }
        @media (max-width: 700px) { .og-cust-grid { grid-template-columns: 1fr; } }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: .8rem .6rem; border-bottom: 1px solid var(--line); font-size: .9rem; vertical-align: middle; }
        th { font-size: .8rem; font-weight: 700; color: var(--muted); background: var(--surface); }
        /* a cell with a second, quieter line: the order with its reference, the route's destination */
        td .cell-main { font-weight: 700; }
        td .cell-sub { display: block; color: var(--muted); font-size: .82rem; font-weight: 400; margin-top: .1rem; }
        td a.row-action { font-weight: 700; text-decoration: none; white-space: nowrap; }
        .table-scroll { overflow-x: auto; }
        .flash { background: #ecfccb; border: 1px solid #bef264; padding: .75rem 1rem; border-radius: .5rem; margin-bottom: 1rem; }
        .flash.warn { background: #fef3c7; border-color: #fde68a; }
        .errors { border-color: #fca5a5; background: #fef2f2; }
        .error { color: #b91c1c; font-size: .85rem; margin-top: -.6rem; margin-bottom: .8rem; }
        h1 { font-size: 1.65rem; margin: 0 0 1rem; letter-spacing: -.01em; }
        h2, h3 { letter-spacing: -.01em; }
        .muted { color: var(--muted); }
        .badge { display: inline-block; padding: .28rem .75rem; border-radius: 999px; font-size: .8rem; font-weight: 500; white-space: nowrap; }
        .grid-info { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .75rem 1rem; }
        .grid-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0 1rem; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1rem; margin-bottom: 1rem; }
        .stats { grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
        .stat { background: white; border: 1px solid var(--line); border-radius: .75rem; padding: 1.1rem 1.25rem; display: block; text-decoration: none; color: inherit; }
        .stat .stat-label { color: var(--muted); font-size: .92rem; }
        .stat strong { display: block; font-size: 1.9rem; margin: .45rem 0 .35rem; line-height: 1.1; }
        .stat .stat-note { color: var(--muted); font-size: .85rem; }
        .tabs { display: flex; gap: .25rem; flex-wrap: wrap; border-bottom: 1px solid var(--line); margin-bottom: 1rem; }
        .tabs a { padding: .7rem 1rem; text-decoration: none; color: var(--muted); border-bottom: 3px solid transparent; font-weight: 700; font-size: .92rem; margin-bottom: -1px; }
        .tabs a.active { color: var(--accent); border-color: var(--accent); }
        /* a search box and dropdowns over a table (user, 2 Dec 2026) */
        .og-table-tools { display: flex; flex-wrap: wrap; gap: .5rem; margin: .5rem 0 .6rem; }
        .og-table-tools input, .og-table-tools select { margin: 0; width: auto; flex: 1 1 9rem; max-width: 16rem; padding: .35rem .55rem; font-size: .85rem; }
        .og-table-tools input { flex: 2 1 12rem; max-width: 22rem; }
        .filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0 .75rem; align-items: end; }
        .actions { display: flex; justify-content: flex-end; gap: .75rem; flex-wrap: wrap; align-items: center; }
        .photos { display: flex; flex-wrap: wrap; gap: .5rem; }
        .photos img { width: 96px; height: 96px; object-fit: cover; border-radius: .4rem; border: 1px solid var(--line); background: #fff; }
        .pagination { display: flex; gap: .35rem; flex-wrap: wrap; margin-top: 1rem; }
        nav[role=navigation] svg { width: 1rem; height: 1rem; }
        .wa-btn { position: fixed; right: 1.25rem; bottom: 4.2rem; z-index: 40; display: inline-flex; align-items: center; gap: .45rem; padding: .6rem .95rem; border-radius: 999px; background: #16a34a; color: #fff; font-weight: 600; font-size: .85rem; text-decoration: none; box-shadow: 0 6px 18px rgba(28,25,23,.18); }
        @media (max-width: 640px) { h1 { font-size: 1.35rem; } }
    </style>
    @include('filament.hooks.searchable-select')
    @include('partials.all-caps')
</head>
<body>
@php
    $portalCustomer = auth()->check() ? \App\Support\PortalSelection::customer() : null;
    $portalBranch = $portalCustomer ? \App\Support\PortalSelection::branch() : null;
    $waNumber = preg_replace('/\D+/', '', (string) (config('og.portal_whatsapp') ?: $portalBranch?->phone));
    if ($waNumber !== '' && str_starts_with($waNumber, '0')) { $waNumber = '6'.$waNumber; }
    $waText = trim($__env->yieldContent('whatsapp_text')) ?: 'Hi O&G Transport, I would like a quotation'.($portalCustomer ? ' for '.$portalCustomer->company_name : '').'.';
    $is = fn (string ...$names) => request()->routeIs(...$names) ? 'active' : '';
@endphp
@php
    $initials = $portalCustomer ? mb_strtoupper(collect(preg_split('/\s+/', trim((string) $portalCustomer->company_name)))->filter()->take(2)->map(fn ($word) => mb_substr($word, 0, 1))->implode('')) : '';
    $waLink = $waNumber !== '' ? 'https://wa.me/'.$waNumber.'?text='.rawurlencode($waText) : null;
@endphp
<div class="pt-top">
    <a class="pt-brand" href="{{ auth()->check() && $portalCustomer ? route('portal.dashboard') : route('portal.login') }}">
        <img src="{{ asset('images/logo-og-circle.png') }}" alt="O&G">
        <span class="pt-brand-text"><strong>O&amp;G Transport</strong><span>Customer portal</span></span>
    </a>
    @auth
        {{-- the account at the right: the company, and under it the company profile, Switch account and Logout --}}
        <details class="pt-account">
            <summary>
                @if ($portalCustomer)
                    <span class="pt-avatar">{{ $initials }}</span>
                    <span class="pt-account-name"><strong>{{ $portalCustomer->company_name }}</strong><span>{{ collect([$portalCustomer->brn, $portalBranch?->code])->filter()->implode(' · ') }}</span></span>
                @else
                    <span class="pt-account-name"><strong>{{ auth()->user()->name }}</strong></span>
                @endif
                <svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5 8 5 5 5-5"/></svg>
            </summary>
            <div class="pt-account-menu">
                @if ($portalCustomer && config('og.portal_full_menu'))
                    <a href="{{ route('portal.profile') }}">Company profile</a>
                    <a href="{{ route('portal.select-company', ['switch' => 1]) }}">Switch account</a>
                @endif
                <form action="{{ route('portal.logout') }}" method="POST">
                    @csrf
                    <button type="submit">Logout</button>
                </form>
            </div>
        </details>
    @endauth
</div>

<div class="pt-shell">
    @auth
        @if ($portalCustomer)
            <nav class="pt-side" aria-label="Portal menu">
                <a class="{{ $is('portal.dashboard') }}" href="{{ route('portal.dashboard') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m3 11 9-8 9 8M5 9.5V20h14V9.5"/></svg>Overview</a>
                @if (config('og.portal_full_menu'))
                    <a class="{{ $is('portal.orders', 'portal.quotations.*', 'portal.enquiry.*') }}" href="{{ route('portal.orders') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path stroke-linecap="round" d="M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01"/></svg>My Orders</a>
                    <a class="{{ $is('portal.csns.*') }}" href="{{ route('portal.csns.index') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2 7h11v9H2zM13 10h4l4 3v3h-8zM6.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM17 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z"/></svg>Deliveries</a>
                    <a class="{{ $is('portal.documents.*', 'portal.statement*') }}" href="{{ route('portal.documents.index') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 3h9l4 4v14H6zM9 12h6M9 16h6"/></svg>Billing &amp; Documents</a>
                @endif
                @if ($waLink)
                    <a class="pt-help" href="{{ $waLink }}" target="_blank" rel="noopener">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 11v5M12 8h.01"/></svg>Need help?</a>
                @endif
            </nav>
        @endif
    @endauth

    <main class="pt-main {{ auth()->check() && $portalCustomer ? '' : 'pt-guest' }} {{ trim($__env->yieldContent('wide')) !== '' ? 'pt-wide' : '' }}">
        <div class="wrap">
            @guest
                <p style="margin:0 0 1rem"><a href="{{ route('portal.login') }}">Login</a> · <a href="{{ route('portal.register') }}">Register</a></p>
            @endguest

            @if (session('status'))
                <div class="flash">{{ session('status') }}</div>
            @endif

            @yield('content')
        </div>
    </main>
</div>

@if ($waNumber !== '' && ! (auth()->check() && $portalCustomer))
    <a class="wa-btn" href="https://wa.me/{{ $waNumber }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.2 8.2 0 0 1-4.2-1.1l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2Zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.3-.4.8-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.8 11.9 11.9 0 0 0 4.6 4c1.7.7 2.4.8 3.2.7.5-.1 1.5-.6 1.8-1.2.2-.6.2-1.1.1-1.2l-.2-.2Z"/></svg>
        WhatsApp us
    </a>
@endif

<button type="button" id="og-back-to-top" aria-label="Back to top" title="Back to top"
        style="position:fixed;right:1.25rem;bottom:1.25rem;z-index:40;display:none;align-items:center;gap:.3rem;padding:.5rem .8rem .5rem .65rem;border-radius:9999px;border:0;background:var(--accent);color:#fff;font-size:.75rem;font-weight:600;box-shadow:0 6px 18px rgba(28,25,23,.18);cursor:pointer">
    <svg viewBox="0 0 20 20" fill="currentColor" width="15" height="15" aria-hidden="true"><path fill-rule="evenodd" d="M10 17a.75.75 0 0 1-.75-.75V5.612L5.29 9.77a.75.75 0 0 1-1.08-1.04l5.25-5.5a.75.75 0 0 1 1.08 0l5.25 5.5a.75.75 0 1 1-1.08 1.04l-3.96-4.158V16.25A.75.75 0 0 1 10 17Z" clip-rule="evenodd"/></svg>
    <span>Top</span>
</button>
<script>
    document.addEventListener('click', event => { document.querySelectorAll('details.pt-account[open]').forEach(menu => { if (! menu.contains(event.target)) menu.removeAttribute('open'); }); });
</script>
<script>
    (function () {
        const btn = document.getElementById('og-back-to-top');
        let ticking = false;
        function update() {
            const doc = document.documentElement;
            const y = window.scrollY;
            const nearBottom = window.innerHeight + y >= doc.scrollHeight - 120;
            btn.style.display = (y > Math.min(400, window.innerHeight * 0.6) || (nearBottom && y > 150)) ? 'inline-flex' : 'none';
            ticking = false;
        }
        window.addEventListener('scroll', () => { if (!ticking) { ticking = true; requestAnimationFrame(update); } }, { passive: true });
        window.addEventListener('resize', update);
        btn.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
        update();
    })();
</script>
<script>
    // Every list answers at once, with no Search / Filter button (user, 2 Dec 2026).
    (function () {
        // 1. a filter form of a list page: sent as soon as a filter is chosen, and shortly after typing stops
        document.querySelectorAll('form.filters').forEach(form => {
            if ((form.method || 'get').toLowerCase() !== 'get') return;
            const key = 'og-filter-focus:' + location.pathname;
            let timer = null;
            const send = () => form.requestSubmit ? form.requestSubmit() : form.submit();

            form.addEventListener('change', event => { if (! event.target.matches('input:not([type]), input[type=text], input[type=search]')) send(); });
            form.addEventListener('input', event => {
                if (! event.target.matches('input:not([type]), input[type=text], input[type=search]')) return;
                clearTimeout(timer);
                timer = setTimeout(() => { try { sessionStorage.setItem(key, event.target.name); } catch (e) {} send(); }, 500);
            });

            // the box being typed in keeps the cursor after the list comes back
            try {
                const name = sessionStorage.getItem(key);
                sessionStorage.removeItem(key);
                const box = name ? form.querySelector('[name="' + name + '"]') : null;
                if (box) { box.focus(); box.setSelectionRange(box.value.length, box.value.length); }
            } catch (e) {}
        });

        // 2. a table not filtered by the server (data-og-filter): a search box, and a dropdown of the values of each
        //    column marked data-filter; the rows follow as the customer types or chooses
        document.querySelectorAll('table[data-og-filter]').forEach(table => {
            const body = table.tBodies[0];
            const rows = body ? [...body.rows].filter(row => row.cells.length > 1) : [];
            if (rows.length < 2) return;

            const text = cell => (cell ? cell.textContent : '').replace(/\s+/g, ' ').trim();
            const tools = document.createElement('div');
            tools.className = 'og-table-tools';
            const search = document.createElement('input');
            search.type = 'search';
            search.placeholder = 'Search';
            search.setAttribute('aria-label', 'Search this list');
            tools.appendChild(search);

            const picks = [];
            [...table.tHead.rows[0].cells].forEach((th, index) => {
                if (! th.hasAttribute('data-filter')) return;
                const values = [...new Set(rows.map(row => text(row.cells[index])).filter(Boolean))].sort();
                if (values.length < 2) return;
                const select = document.createElement('select');
                select.setAttribute('aria-label', text(th));
                select.innerHTML = '<option value="">' + text(th) + ': all</option>';
                values.forEach(value => { const o = document.createElement('option'); o.value = value; o.textContent = value; select.appendChild(o); });
                tools.appendChild(select);
                picks.push([index, select]);
            });

            const none = body.insertRow();
            none.innerHTML = '<td colspan="' + table.tHead.rows[0].cells.length + '" class="muted">Nothing matches.</td>';
            none.style.display = 'none';

            const apply = () => {
                const term = search.value.trim().toLowerCase();
                let shown = 0;
                rows.forEach(row => {
                    const ok = (term === '' || text(row).toLowerCase().includes(term)) && picks.every(([index, select]) => select.value === '' || text(row.cells[index]) === select.value);
                    row.style.display = ok ? '' : 'none';
                    if (ok) shown++;
                });
                none.style.display = shown ? 'none' : '';
            };
            tools.addEventListener('input', apply);
            tools.addEventListener('change', apply);
            (table.closest('.table-scroll') || table).before(tools);
        });
    })();
</script>
</body>
</html>
