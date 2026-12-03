{{-- "Billing & Documents" of the client's portal design (user, 3 Dec 2026): the financial documents in one place, the
     statement of account as its last tab (it was a page of its own in the menu). $active: a document tab, or 'statement'. --}}
@php
    $billingTabs = ['invoices' => 'Invoices / Cash Bills', 'receipts' => 'Receipts', 'proformas' => 'Proforma', 'einvoices' => 'E-invoices'];
    $keep = array_filter(['from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null]);
@endphp
<div class="page-head">
    <div>
        <h1>Billing &amp; Documents</h1>
        <p class="page-sub">All your financial documents in one place.</p>
    </div>
</div>

<div class="tabs">
    @foreach ($billingTabs as $key => $label)
        <a class="{{ $active === $key ? 'active' : '' }}" href="{{ route('portal.documents.index', ['tab' => $key] + $keep) }}">{{ $label }}</a>
    @endforeach
    <a class="{{ $active === 'statement' ? 'active' : '' }}" href="{{ route('portal.statement') }}">Statement</a>
</div>
