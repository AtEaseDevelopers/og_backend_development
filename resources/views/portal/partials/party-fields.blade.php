{{-- The boxes of a consignor / consignee on the Company profile (user, 3 Dec 2026): its name, address, area and its
     own person in charge. $party is the record being changed, or null for a new one. --}}
<div class="grid-form">
    <div><label>Name *</label><input name="name" value="{{ $party ? $party->name : old('name') }}" required maxlength="255"></div>
    <div><label>Area</label>
        <select name="location_id">
            <option value="">— Not set —</option>
            @foreach ($areas as $id => $name)
                <option value="{{ $id }}" @selected((string) ($party ? $party->location_id : old('location_id')) === (string) $id)>{{ $name }}</option>
            @endforeach
        </select>
    </div>
    <div><label>Person in charge</label><input name="pic_name" value="{{ $party ? $party->pic_name : old('pic_name') }}" maxlength="150"></div>
    <div><label>Contact number</label><input name="phone" value="{{ $party ? $party->phone : old('phone') }}" maxlength="50"></div>
</div>
<label>Address *</label>
<textarea name="address" rows="2" required maxlength="1000" placeholder="Unit, building, street, postcode, town, state">{{ $party ? $party->address : old('address') }}</textarea>
