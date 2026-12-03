@extends('layouts.portal')

@section('title', 'Company profile')

@php
    use App\Domains\MasterData\Models\CustomerProfileChange;
    $pickup = $customer->addresses->where('type', 'pickup');
    $delivery = $customer->addresses->where('type', '!=', 'pickup');
@endphp

@section('content')
{{-- The Company profile as the place to manage the account (the client's portal design, and the user's list of 3 Dec
     2026): the company and its billing address, the login and its password, the consignors / consignees with their own
     location and person in charge, the contacts and addresses, the notifications and the history - a tab each. --}}
<div class="page-head">
    <div>
        <h1>Company profile</h1>
        <p class="page-sub">Manage your company details, login, consignors / consignees, contacts and saved addresses.</p>
    </div>
</div>

<div class="tabs">
    @foreach ($tabs as $key => $label)
        <a class="{{ $tab === $key ? 'active' : '' }}" href="{{ route('portal.profile', ['tab' => $key]) }}">{{ $label }}</a>
    @endforeach
</div>

@if ($errors->any())
    <div class="card errors">@foreach ($errors->all() as $error)<div class="error" style="margin:0">{{ $error }}</div>@endforeach</div>
@endif

@if ($pending->isNotEmpty())
    <div class="flash warn">
        <strong>Waiting for O&amp;G verification:</strong>
        @foreach ($pending as $change)<div>{{ $change->summary() }} <span class="muted">({{ $change->created_at->format('d/m/Y H:i') }})</span></div>@endforeach
    </div>
@endif

@if ($tab === 'company')
<div class="card">
    <h3>Company details &amp; billing address</h3>
    <p class="muted" style="margin-top:-.5rem">Changes to the company name, BRN, TIN or SST number apply after O&amp;G verifies them. Address, phone and email change at once.</p>
    <form method="POST" action="{{ route('portal.profile.company') }}">
        @csrf
        <div class="grid-form">
            <div><label>Company name *</label><input name="company_name" value="{{ old('company_name', $customer->company_name) }}" required></div>
            <div><label>BRN *</label><input name="brn" value="{{ old('brn', $customer->brn) }}" required></div>
            <div><label>TIN</label><input name="tin" value="{{ old('tin', $customer->tin) }}"></div>
            <div><label>SST registration no.</label><input name="sst_registration_no" value="{{ old('sst_registration_no', $customer->sst_registration_no) }}"></div>
            <div><label>Contact number</label><input name="phone" value="{{ old('phone', $customer->phone) }}"></div>
            <div><label>Company email</label><input type="email" name="email" value="{{ old('email', $customer->email) }}"></div>
        </div>
        {{-- the billing address in boxes (user, 1 Dec 2026), as the pickup and drop-off addresses of an order --}}
        @php $billing = $customer->billingAddressParts(); @endphp
        <label>Billing address</label>
        <textarea name="address" rows="2" placeholder="Unit, building, street">{{ old('address', $billing['street']) }}</textarea>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:0 1rem">
            <div><label>City</label><input name="city" maxlength="100" value="{{ old('city', $billing['city']) }}"></div>
            <div><label>Postcode</label><input name="postcode" maxlength="20" value="{{ old('postcode', $billing['postcode']) }}"></div>
            <div><label>State</label><input name="state" maxlength="100" value="{{ old('state', $billing['state']) }}"></div>
        </div>
        <div class="actions"><button type="submit">Save company details</button></div>
    </form>
</div>


@elseif ($tab === 'login')
<div class="card">
    <h3>Your login</h3>
    <p class="muted" style="margin-top:-.5rem">The name and the email you sign in to this portal with.</p>
    <form method="POST" action="{{ route('portal.profile.login') }}">
        @csrf
        <div class="grid-form">
            <div><label>Your name *</label><input name="name" value="{{ old('name', auth()->user()->name) }}" required maxlength="255"></div>
            <div><label>Login email *</label><input type="email" name="email" value="{{ old('email', auth()->user()->email) }}" required maxlength="255"></div>
        </div>
        <div class="actions"><button type="submit">Save login details</button></div>
    </form>
</div>

<div class="card">
    <h3>Change password</h3>
    <form method="POST" action="{{ route('portal.profile.password') }}" autocomplete="off">
        @csrf
        <div class="grid-form">
            <div><label>Current password *</label><input type="password" name="current_password" required autocomplete="current-password"></div>
            <div><label>New password * <span class="muted">(at least 8 characters)</span></label><input type="password" name="password" required minlength="8" autocomplete="new-password"></div>
            <div><label>New password again *</label><input type="password" name="password_confirmation" required minlength="8" autocomplete="new-password"></div>
        </div>
        <div class="actions"><button type="submit">Change password</button></div>
    </form>
</div>

<div class="card">
    <h3>Forgot your current password?</h3>
    <form method="POST" action="{{ route('portal.profile.password-link') }}" class="actions" style="justify-content:space-between">
        @csrf
        <span class="muted">We email a link to <strong>{{ auth()->user()->email }}</strong> to choose a new password.</span>
        <button type="submit" class="secondary">Email me a reset link</button>
    </form>
</div>

@elseif ($tab === 'parties')
<div class="card">
    <h3>Consignors &amp; consignees</h3>
    <p class="muted" style="margin-top:-.5rem">The senders and receivers you ship from and to. Each has its own address, area and person in charge, and can be chosen as the consignee on a new order.</p>
    @foreach ($parties as $party)
        @if ($party->customer_id)
            {{-- the company's own row: it follows the company details --}}
            <div style="border:1px solid var(--line);border-radius:.5rem;padding:.6rem .8rem;margin-bottom:.5rem">
                <strong>{{ $party->name }}</strong> <span class="badge" style="background:var(--accent-soft);color:var(--accent)">Your company</span>
                <div class="muted" style="font-size:.88rem;margin-top:.2rem">{{ collect([$party->address, $party->location?->name, $party->pic_name, $party->phone])->filter()->implode(' · ') ?: '—' }}</div>
                <div class="muted" style="font-size:.8rem;margin-top:.2rem">Change it under <a href="{{ route('portal.profile', ['tab' => 'company']) }}">Company &amp; billing address</a>.</div>
            </div>
            @continue
        @endif
        <details style="border:1px solid var(--line);border-radius:.5rem;padding:.6rem .8rem;margin-bottom:.5rem">
            <summary style="cursor:pointer"><strong>{{ $party->name }}</strong>@if ($party->location) <span class="muted">· {{ $party->location->name }}</span>@endif — <span class="muted">{{ \Illuminate\Support\Str::limit((string) $party->address, 80) }}</span></summary>
            <form method="POST" action="{{ route('portal.profile.parties.update', $party->id) }}" style="margin-top:.75rem">
                @csrf @method('PUT')
                @include('portal.partials.party-fields', ['party' => $party])
                <div class="actions">
                    <button type="submit" class="danger small" form="del-party-{{ $party->id }}" onclick="return confirm('Remove {{ addslashes($party->name) }} from your list?')">Remove</button>
                    <button type="submit" class="small">Save</button>
                </div>
            </form>
            <form id="del-party-{{ $party->id }}" method="POST" action="{{ route('portal.profile.parties.destroy', $party->id) }}" style="display:none">@csrf @method('DELETE')</form>
        </details>
    @endforeach
    <details @if ($parties->whereNull('customer_id')->isEmpty() || $errors->any()) open @endif style="border:1px dashed var(--line);border-radius:.5rem;padding:.6rem .8rem">
        <summary style="cursor:pointer;color:var(--accent);font-weight:600">+ Add consignor / consignee</summary>
        <form method="POST" action="{{ route('portal.profile.parties.store') }}" style="margin-top:.75rem">
            @csrf
            @include('portal.partials.party-fields', ['party' => null])
            <div class="actions"><button type="submit" class="small">Add</button></div>
        </form>
    </details>
</div>

@elseif ($tab === 'contacts')
<div class="card">
    <h3>Persons in charge</h3>
    <div class="table-scroll">
    <table>
        <thead><tr><th>Name</th><th>Contact number</th><th>Email</th><th>Default</th><th></th></tr></thead>
        <tbody>
        @foreach ($customer->pics as $pic)
            @php $f = 'pic-'.$pic->id; @endphp
            <tr>
                <td><input form="{{ $f }}" name="name" value="{{ $pic->name }}" required style="margin:0"></td>
                <td><input form="{{ $f }}" name="phone" value="{{ $pic->phone }}" style="margin:0"></td>
                <td><input form="{{ $f }}" type="email" name="email" value="{{ $pic->email }}" style="margin:0"></td>
                <td><input form="{{ $f }}" type="checkbox" name="is_default" value="1" @checked($pic->is_default)></td>
                <td style="white-space:nowrap;text-align:right">
                    <button type="submit" class="small danger" form="del-{{ $f }}" onclick="return confirm('Remove this person in charge?')">Remove</button>
                    <button type="submit" class="small" form="{{ $f }}">Save</button>
                </td>
            </tr>
        @endforeach
        <tr>
            <td><input form="pic-new" name="name" placeholder="New PIC name" required style="margin:0"></td>
            <td><input form="pic-new" name="phone" placeholder="Contact number" style="margin:0"></td>
            <td><input form="pic-new" type="email" name="email" placeholder="Email" style="margin:0"></td>
            <td><input form="pic-new" type="checkbox" name="is_default" value="1"></td>
            <td style="text-align:right"><button type="submit" class="small" form="pic-new">Add</button></td>
        </tr>
        </tbody>
    </table>
    </div>
    <form id="pic-new" method="POST" action="{{ route('portal.profile.pics.store') }}">@csrf</form>
    @foreach ($customer->pics as $pic)
        <form id="pic-{{ $pic->id }}" method="POST" action="{{ route('portal.profile.pics.update', $pic) }}">@csrf @method('PUT')</form>
        <form id="del-pic-{{ $pic->id }}" method="POST" action="{{ route('portal.profile.pics.destroy', $pic) }}">@csrf @method('DELETE')</form>
    @endforeach
</div>


@foreach (['pickup' => ['Pickup addresses', $pickup], 'delivery' => ['Delivery addresses', $delivery]] as $type => [$title, $addresses])
    <div class="card">
        <h3>{{ $title }}</h3>
        @foreach ($addresses as $address)
            <details style="border:1px solid var(--line);border-radius:.5rem;padding:.6rem .8rem;margin-bottom:.5rem">
                <summary style="cursor:pointer"><strong>{{ $address->label ?: 'Address' }}</strong>@if ($address->is_default) <span class="muted">(default)</span>@endif — <span class="muted">{{ \Illuminate\Support\Str::limit($address->address, 80) }}</span></summary>
                <form method="POST" action="{{ route('portal.profile.addresses.update', $address) }}" style="margin-top:.75rem">
                    @csrf @method('PUT')
                    @include('portal.partials.address-fields', ['address' => $address, 'type' => $type])
                    <div class="actions">
                        <button type="submit" class="danger small" form="del-address-{{ $address->id }}" onclick="return confirm('Remove this address?')">Remove</button>
                        <button type="submit" class="small">Save</button>
                    </div>
                </form>
                <form id="del-address-{{ $address->id }}" method="POST" action="{{ route('portal.profile.addresses.destroy', $address) }}" style="display:none">@csrf @method('DELETE')</form>
            </details>
        @endforeach
        <details @if ($addresses->isEmpty()) open @endif style="border:1px dashed var(--line);border-radius:.5rem;padding:.6rem .8rem">
            <summary style="cursor:pointer;color:var(--accent);font-weight:600">+ Add {{ $type }} address</summary>
            <form method="POST" action="{{ route('portal.profile.addresses.store') }}" style="margin-top:.75rem">
                @csrf
                @include('portal.partials.address-fields', ['address' => null, 'type' => $type])
                <div class="actions"><button type="submit" class="small">Add address</button></div>
            </form>
        </details>
    </div>
@endforeach


@else
<div class="card">
    <h3>Email notifications</h3>
    <form method="POST" action="{{ route('portal.profile.notifications') }}" class="actions" style="justify-content:space-between">
        @csrf
        <label style="display:flex;align-items:center;margin:0;color:var(--ink);font-size:.95rem">
            <input type="checkbox" name="email_notifications" value="1" @checked($customer->email_notifications)>
            Email me about quotations, payments, invoices and deliveries
        </label>
        <button type="submit" class="small">Save</button>
    </form>
    <p class="muted" style="margin:.5rem 0 0;font-size:.85rem">Account emails (email verification, password reset) are always sent.</p>
</div>


<div class="card">
    <h3>Change history</h3>
    <div class="table-scroll">
    <table>
        <thead><tr><th>When</th><th>By</th><th>Section</th><th>Change</th><th>Status</th></tr></thead>
        <tbody>
        @forelse ($history as $change)
            <tr>
                <td style="white-space:nowrap">{{ $change->created_at->format('d/m/Y H:i') }}</td>
                <td>{{ $change->user?->name ?? '—' }}</td>
                <td>{{ $change->sectionLabel() }} <span class="muted">· {{ $change->action }}</span></td>
                <td style="font-size:.85rem">{{ $change->summary() }}</td>
                <td>{!! \App\Support\PortalBadge::html(['label' => $change->statusLabel(), 'tone' => match ($change->status) {
                    CustomerProfileChange::STATUS_PENDING => 'amber',
                    CustomerProfileChange::STATUS_REJECTED => 'red',
                    CustomerProfileChange::STATUS_APPROVED => 'green',
                    default => 'stone',
                }]) !!}
                    @if ($change->review_remarks)<div class="muted" style="font-size:.8rem">{{ $change->review_remarks }}</div>@endif
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">No changes yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</div>
@endif
@endsection
