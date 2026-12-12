@extends('layouts.master')
@section('title') Pricing and Commission @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') API Pricing and Commission @endslot
@endcomponent

<div class="alert alert-secondary">
    Rates are read from your saved plan. This page cannot change a rate, a wallet balance, or a recharge commission.
    Profit and loss use the commission already stored on your reports.
</div>

<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="card h-100"><div class="card-body">
            <small class="text-muted">Custom Rate Plan</small>
            <h4 class="mb-1">{{ $plan['name'] !== '' ? $plan['name'] : 'No plan assigned' }}</h4>
            <div class="text-muted">{{ $plan['id'] > 0 ? 'Plan id '.$plan['id'] : 'Ask admin to assign a scheme.' }}</div>
        </div></div>
    </div>
    <div class="col-md-8">
        <div class="card h-100"><div class="card-body">
            <small class="text-muted">Profit / Loss · {{ \Carbon\Carbon::parse($from)->format('d-m-Y') }} to {{ \Carbon\Carbon::parse($to)->format('d-m-Y') }}</small>
            @if($totals['net'] < 0)
                <h3 class="text-danger mb-1">Loss ₹ {{ number_format(abs($totals['net']), 2) }}</h3>
            @elseif($totals['net'] > 0)
                <h3 class="text-success mb-1">Profit ₹ {{ number_format($totals['net'], 2) }}</h3>
            @else
                <h3 class="mb-1">No profit or loss</h3>
            @endif
            <div>Recharge commission ₹ {{ number_format($totals['recharge'], 2) }}</div>
            <div>Commission credited ₹ {{ number_format($totals['credited'], 2) }}</div>
            <div>Reverse commission ₹ {{ number_format($totals['reversed'], 2) }}</div>
            <a href="{{ url('users/user-reports/profit-report') }}">Open Profit Report</a>
        </div></div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><h4 class="card-title mb-0">Operator-wise API Rate</h4></div>
    <div class="card-body">
        <form method="GET" action="{{ route('userApiPricing') }}" class="row g-2 align-items-end mb-3">
            <div class="col-md-3">
                <label class="form-label mb-0">Commission</label>
                <select name="bucket" class="form-select">
                    @foreach(['all' => 'All', 'prepaid' => 'Prepaid Commission', 'postpaid' => 'Postpaid Commission', 'dth' => 'DTH Commission', 'bbps' => 'BBPS Commission'] as $key => $label)
                        <option value="{{ $key }}" {{ $bucket === $key ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0">From</label>
                <input type="date" name="from_date" class="form-control" value="{{ $from }}">
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0">To</label>
                <input type="date" name="to_date" class="form-control" value="{{ $to }}">
            </div>
            <div class="col-md-2"><button class="btn btn-secondary" type="submit">Show</button></div>
        </form>
        <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
                <thead>
                    <tr>
                        <th>Operator</th>
                        <th>Group</th>
                        <th>Type</th>
                        <th>Rate</th>
                        <th>Amount slabs</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rates as $row)
                        @php
                            [$type, $value] = \helpers::commissionFieldsForRole($row, $roleId);
                            $providerSlabs = $slabs[$row->provider_id] ?? collect();
                        @endphp
                        <tr>
                            <td>{{ $row->provider_name }}</td>
                            <td>{{ ucfirst($bucketNames[(int) $row->service_id] ?? 'bbps') }}</td>
                            <td>{{ $type !== '' ? $type : 'Not set' }}</td>
                            <td>{{ $value !== '' ? $value : 'Not set' }}</td>
                            <td>
                                @forelse($providerSlabs as $slab)
                                    @php [$slabType, $slabValue] = \helpers::commissionFieldsForRole($slab, $roleId); @endphp
                                    <div>{{ $slab->min_amount }} - {{ $slab->max_amount }} : {{ $slabType !== '' ? $slabType : 'Not set' }} {{ $slabValue !== '' ? $slabValue : '' }}</div>
                                @empty
                                    -
                                @endforelse
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted">No operator rate is saved on this plan for the selected group.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h4 class="card-title mb-0">Commission History</h4></div>
    <div class="card-body">
        <p class="text-muted">Latest 100 stored commission rows for the selected dates. The profit figure above uses every matching row, not only this list.</p>
        <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Order</th>
                        <th>Number</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($history as $row)
                        @php
                            $figure = $row->transaction_type === 'Recharge' ? (float) $row->commission : (float) $row->amount;
                            if ($row->transaction_type === 'Reverse Commission') {
                                $figure = 0 - abs($figure);
                            }
                        @endphp
                        <tr>
                            <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                            <td>{{ $row->order_id }}</td>
                            <td>{{ $row->number ?: '-' }}</td>
                            <td>{{ $row->transaction_type }}</td>
                            <td>{{ $row->status }}</td>
                            <td>₹ {{ number_format($figure, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted">No commission rows on the selected dates.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
