@extends('layouts.master')
@section('title') Wallet @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Fund @endslot
@slot('title') Wallet Management @endslot
@endcomponent

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="alert alert-danger">{{ session('error') }}</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-body">
                <small class="text-muted">Wallet Balance</small>
                <h3 class="mb-1">₹ {{ number_format($balance, 2) }}</h3>
                <div class="text-muted">Opening ₹ {{ number_format($opening, 2) }} · Closing ₹ {{ number_format($closing, 2) }}</div>
                <div class="small text-muted mt-1">{{ \Carbon\Carbon::parse($fromDay)->format('d-m-Y') }} to {{ \Carbon\Carbon::parse($toDay)->format('d-m-Y') }}</div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-body">
                <small class="text-muted">Credit / Debit</small>
                <div class="fw-semibold text-success">Credit ₹ {{ number_format($totalCredit, 2) }}</div>
                <div class="fw-semibold text-danger">Debit ₹ {{ number_format($totalDebit, 2) }}</div>
                <a href="{{ url('users/user-reports/account-report') }}">Open full ledger</a>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-body">
                <small class="text-muted">Minimum balance</small>
                <div>Maintain lock: <strong>₹ {{ number_format($maintain, 2) }}</strong></div>
                <div>Company alert: <strong>₹ {{ number_format($companyAlert, 2) }}</strong></div>
                <div>Your alert: <strong>{{ $personalAlert > 0 ? '₹ '.number_format($personalAlert, 2) : 'Not set' }}</strong></div>
                @if($effectiveAlert > 0 && $balance < $effectiveAlert)
                    <div class="alert alert-warning py-2 mt-2 mb-0">Balance is below ₹ {{ number_format($effectiveAlert, 2) }}. Add money.</div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h4 class="card-title mb-0">Add Money Request</h4></div>
            <div class="card-body">
                <div class="d-flex gap-2 flex-wrap mb-3">
                    <a class="btn btn-primary" href="{{ url('users/fund/fund-request') }}">New add-money request</a>
                    <a class="btn btn-outline-primary" href="{{ route('userAddMoney') }}">Add Money</a>
                    <a class="btn btn-outline-secondary" href="{{ url('users/fund/fund-report') }}">Fund Report</a>
                    <a class="btn btn-outline-secondary" href="{{ route('userPaymentReceipts') }}">Payment History</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Order</th>
                                <th>Mode</th>
                                <th>Amount</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($requests as $row)
                                <tr>
                                    <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                    <td>{{ $row->order_id }}</td>
                                    <td>{{ $row->transfer_mode ?? '-' }}</td>
                                    <td>₹ {{ number_format((float) $row->amount, 2) }}</td>
                                    <td>{{ $row->status }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted">No add-money requests yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h4 class="card-title mb-0">Minimum Wallet Balance Alert</h4></div>
            <div class="card-body">
                <p class="text-muted">The maintain lock is set by admin and still blocks a recharge that would drop the wallet to that amount. This form does not change the wallet or that lock.</p>
                <form method="POST" action="{{ route('userWalletAlert') }}">
                    @csrf
                    <label class="form-label">Alert me when balance is below</label>
                    <input type="text" name="wallet_alert_below" class="form-control" inputmode="decimal" value="{{ old('wallet_alert_below', $personalAlert > 0 ? number_format($personalAlert, 2, '.', '') : '') }}" placeholder="0 to clear">
                    <small class="text-muted d-block mt-1">Use 0 to clear your own alert. If the company alert is higher, that higher amount is still used. Highest active alert now: ₹ {{ number_format($effectiveAlert, 2) }}.</small>
                    <button type="submit" class="btn btn-primary mt-3">Save alert</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h4 class="card-title mb-0">Credit / Debit History and Wallet Ledger</h4>
    </div>
    <div class="card-body">
        <form method="GET" action="{{ route('userWallet') }}" class="row g-2 align-items-end mb-3">
            <div class="col-md-3">
                <label class="form-label mb-0">From</label>
                <input type="date" name="from_date" class="form-control" value="{{ $fromDay }}">
            </div>
            <div class="col-md-3">
                <label class="form-label mb-0">To</label>
                <input type="date" name="to_date" class="form-control" value="{{ $toDay }}">
            </div>
            <div class="col-md-2">
                <button class="btn btn-secondary" type="submit">Show</button>
            </div>
        </form>
        <p class="text-muted">Only Credit and Debit rows already stored on your wallet ledger. Amounts are not recalculated.</p>
        <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Order</th>
                        <th>Type</th>
                        <th>Credit/Debit</th>
                        <th>Amount</th>
                        <th>Opening</th>
                        <th>Closing</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($movements as $row)
                        <tr>
                            <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                            <td>{{ $row->order_id }}</td>
                            <td>{{ $row->transaction_type }}</td>
                            <td>{{ $row->fund_type }}</td>
                            <td>₹ {{ number_format((float) $row->amount, 2) }}</td>
                            <td>₹ {{ number_format((float) $row->opening_balance, 2) }}</td>
                            <td>₹ {{ number_format((float) $row->closing_balance, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted">No credit or debit rows on the selected dates.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h4 class="card-title mb-0">Payment History</h4></div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Receipt</th>
                                <th>Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($receipts as $row)
                                <tr>
                                    <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                    <td><a href="{{ route('userReceiptPdf', $row->id) }}">{{ $row->receipt_number }}</a></td>
                                    <td>₹ {{ number_format((float) $row->amount, 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-muted">No payment receipts yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h4 class="card-title mb-0">Low Balance Notification</h4></div>
            <div class="card-body">
                <p class="text-muted mb-2">One portal notice per day while the balance stays under the alert. WhatsApp still uses the company alert and is not sent again the same day.</p>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Notice</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($notices as $row)
                                <tr>
                                    <td>{{ $row->notice_date ? \Carbon\Carbon::parse($row->notice_date)->format('d-m-Y') : '-' }}</td>
                                    <td>{{ $row->message }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="2" class="text-center text-muted">No low-balance notices yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
