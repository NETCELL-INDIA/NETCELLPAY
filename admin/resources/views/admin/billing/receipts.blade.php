@extends('layouts.master')
@section('title') Payment Receipts @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Billing @endslot
@slot('title') Payment Receipts @endslot
@endcomponent
@if(session('billing_message'))<div class="alert alert-info">{{ session('billing_message') }}</div>@endif
<div class="card"><div class="card-body">
<form method="get" class="row g-2 align-items-end">
    <div class="col-md-2"><label class="form-label" for="from_date">From</label><input type="date" id="from_date" name="from_date" class="form-control" value="{{ $from }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="to_date">To</label><input type="date" id="to_date" name="to_date" class="form-control" value="{{ $to }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="name">Name</label><input id="name" name="name" class="form-control" value="{{ request('name') }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="mobile">Mobile</label><input id="mobile" name="mobile" class="form-control" value="{{ request('mobile') }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="number">Receipt no</label><input id="number" name="number" class="form-control" value="{{ request('number') }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="transaction_id">Transaction</label><input id="transaction_id" name="transaction_id" class="form-control" value="{{ request('transaction_id') }}" autocomplete="off"></div>
    <div class="col-md-2"><label class="form-label" for="method">Method</label>
        <select id="method" name="method" class="form-select" autocomplete="off"><option value="">All</option><option value="UPI" {{ request('method')==='UPI'?'selected':'' }}>UPI</option><option value="QR" {{ request('method')==='QR'?'selected':'' }}>QR</option></select>
    </div>
    <div class="col-md-2"><button class="btn btn-primary">Search</button></div>
</form>
<div class="table-responsive mt-3"><table class="table table-sm table-bordered">
<thead><tr><th>Receipt</th><th>Customer</th><th>Mobile</th><th>Transaction</th><th>Method</th><th>Amount</th><th>Date</th><th>Status</th><th></th></tr></thead>
<tbody>
@forelse($rows as $row)
<tr>
    <td>{{ $row->receipt_number }}</td>
    <td>{{ trim(($row->first_name ?? '').' '.($row->last_name ?? '')) }}</td>
    <td>{{ $row->mobile_number }}</td>
    <td>{{ $row->order_id }}</td>
    <td>{{ $row->payment_method }}</td>
    <td>₹{{ number_format((float) $row->amount, 2) }}</td>
    <td>{{ $row->receipt_date }}</td>
    <td>{{ $row->status }}</td>
    <td>
        <a href="{{ url('admin/billing/receipts/'.$row->id.'/pdf') }}">PDF</a>
        @if($row->share_token)
            <a target="_blank" href="{{ request()->getSchemeAndHttpHost().'/billing/document/'.$row->share_token }}">View</a>
        @endif
        <form method="post" action="{{ url('admin/billing/receipts/'.$row->id.'/resend') }}" class="d-inline">@csrf<button class="btn btn-link btn-sm p-0">Resend</button></form>
    </td>
</tr>
@empty
<tr><td colspan="9" class="text-center text-muted">No receipts in this range.</td></tr>
@endforelse
</tbody></table></div>
</div></div>
@endsection
