@extends('layouts.master')
@section('title') GST Settings @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Billing @endslot
@slot('title') GST and company billing settings @endslot
@endcomponent
@if(session('billing_message'))<div class="alert alert-info">{{ session('billing_message') }}</div>@endif
<div class="alert alert-warning">GST is not calculated on the wallet deposit. An invoice is created only when GST registration is ON, the service-fee invoice switch is ON, Add Money charge is ON, and the configured rate is above zero. The invoice taxable value is that service fee.</div>
<div class="card"><div class="card-body">
<form method="post" action="{{ url('admin/billing/settings') }}" class="row g-3">
    @csrf
    <div class="col-md-6"><label class="form-label" for="company_legal_name">Legal name</label><input id="company_legal_name" name="company_legal_name" class="form-control" value="{{ $settings->company_legal_name }}" autocomplete="organization"></div>
    <div class="col-md-6"><label class="form-label" for="gstin">GSTIN</label><input id="gstin" name="gstin" class="form-control" maxlength="20" value="{{ $settings->gstin }}" autocomplete="off"></div>
    <div class="col-md-12"><label class="form-label" for="company_address">Registered address</label><input id="company_address" name="company_address" class="form-control" value="{{ $settings->company_address }}" autocomplete="street-address"></div>
    <div class="col-md-4"><label class="form-label" for="state_name">State</label><input id="state_name" name="state_name" class="form-control" value="{{ $settings->state_name }}" autocomplete="address-level1"></div>
    <div class="col-md-2"><label class="form-label" for="state_code">State code</label><input id="state_code" name="state_code" class="form-control" value="{{ $settings->state_code }}" autocomplete="off"></div>
    <div class="col-md-3"><label class="form-label" for="invoice_prefix">Invoice prefix</label><input id="invoice_prefix" name="invoice_prefix" class="form-control" value="{{ $settings->invoice_prefix }}" autocomplete="off"></div>
    <div class="col-md-3"><label class="form-label" for="receipt_prefix">Receipt prefix</label><input id="receipt_prefix" name="receipt_prefix" class="form-control" value="{{ $settings->receipt_prefix }}" autocomplete="off"></div>
    <div class="col-md-3"><label class="form-label" for="default_sac">Default SAC</label><input id="default_sac" name="default_sac" class="form-control" value="{{ $settings->default_sac }}" autocomplete="off"></div>
    <div class="col-md-3"><label class="form-label" for="default_gst_rate">GST rate %</label><input id="default_gst_rate" name="default_gst_rate" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ $settings->default_gst_rate }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="cgst_rate">CGST %</label><input id="cgst_rate" name="cgst_rate" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ $settings->cgst_rate }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="sgst_rate">SGST %</label><input id="sgst_rate" name="sgst_rate" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ $settings->sgst_rate }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="igst_rate">IGST %</label><input id="igst_rate" name="igst_rate" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ $settings->igst_rate }}" autocomplete="off"></div>
    <div class="col-md-3"><label class="form-label" for="tax_mode">Price mode</label>
        <select id="tax_mode" name="tax_mode" class="form-select" autocomplete="off">
            <option value="exclusive" {{ $settings->tax_mode === 'exclusive' ? 'selected' : '' }}>Tax exclusive</option>
            <option value="inclusive" {{ $settings->tax_mode === 'inclusive' ? 'selected' : '' }}>Tax inclusive</option>
        </select>
    </div>
    <div class="col-md-6"><label class="form-label" for="signatory">Signatory</label><input id="signatory" name="signatory" class="form-control" value="{{ $settings->signatory }}" autocomplete="off"></div>
    <div class="col-md-12"><label class="form-label" for="terms">Terms</label><textarea id="terms" name="terms" class="form-control" rows="3">{{ $settings->terms }}</textarea></div>
    <div class="col-md-12">
        <div class="form-check"><input class="form-check-input" type="checkbox" id="is_gst_registered" name="is_gst_registered" value="1" {{ (int) $settings->is_gst_registered === 1 ? 'checked' : '' }}><label class="form-check-label" for="is_gst_registered">GST registered</label></div>
        <div class="form-check"><input class="form-check-input" type="checkbox" id="invoice_service_fee" name="invoice_service_fee" value="1" {{ (int) $settings->invoice_service_fee === 1 ? 'checked' : '' }}><label class="form-check-label" for="invoice_service_fee">Raise a GST invoice on the Add Money service fee</label></div>
        <div class="form-check"><input class="form-check-input" type="checkbox" id="reverse_charge" name="reverse_charge" value="1" {{ (int) $settings->reverse_charge === 1 ? 'checked' : '' }}><label class="form-check-label" for="reverse_charge">Reverse charge applicable</label></div>
    </div>
    <div class="col-md-12"><button class="btn btn-primary">Save</button></div>
</form>
</div></div>
@endsection
