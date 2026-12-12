@extends('layouts.master')
@section('title') Transactions @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') Transaction Management @endslot
@endcomponent

<div class="alert alert-secondary">
    Transaction ID is the Order Id. Operator Reference ID is the Operator Id. Duplicate protection is unchanged: the same number, amount and operator stay blocked while a recharge is pending, and for the set minutes after success. A failed recharge can be tried again. Check status never sends a second recharge.
</div>

<div class="row g-3">
    <div class="col-md-4">
        <div class="card h-100"><div class="card-body">
            <h5>Recharge History</h5>
            <p class="text-muted">Mobile and other recharges, with Success, Failed and Pending filters, CSV and Excel.</p>
            <a class="btn btn-primary" href="{{ url('users/user-reports/recharge-report') }}">Open</a>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card h-100"><div class="card-body">
            <h5>DTH History</h5>
            <p class="text-muted">Only DTH recharges. Same status filter, transaction id, operator reference, CSV and Excel.</p>
            <a class="btn btn-primary" href="{{ route('userDthHistory') }}">Open</a>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card h-100"><div class="card-body">
            <h5>Bill Payment History</h5>
            <p class="text-muted">Bill payments with status filter, transaction id, operator reference, CSV and Excel.</p>
            <a class="btn btn-primary" href="{{ url('users/user-reports/bill-payment-report') }}">Open</a>
        </div></div>
    </div>
</div>
@endsection
