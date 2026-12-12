@extends('layouts.master')
@section('title') Reports and Downloads @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') Reports and Downloads @endslot
@endcomponent

<div class="card mb-3"><div class="card-body">
    <form method="GET" class="row gy-3">
        <div class="col-md-3">
            <label class="form-label">Day</label>
            <input type="date" name="date" class="form-control" value="{{ $day }}">
        </div>
        <div class="col-md-3">
            <label class="form-label">Month</label>
            <input type="month" name="month" class="form-control" value="{{ $month }}">
        </div>
        <div class="col-md-2 d-flex align-items-end">
            <button class="btn btn-primary" type="submit">Show</button>
        </div>
    </form>
    <p class="text-muted mt-3 mb-0">Day reports use the selected day. Monthly report and GST list use the selected month, and the month never goes past today. Existing Daybook, Account, Recharge, and Profit downloads are unchanged.</p>
</div></div>

<div class="row g-3">
    @foreach([
        ['daily', 'Daily Transaction Report', $dailyCount.' transactions on '.$day],
        ['monthly', 'Monthly Transaction Report', $monthlyCount.' transactions from '.$monthFrom.' to '.$monthTo],
        ['wallet', 'Wallet Statement', 'Opening '.$wallet['opening'].' and closing '.$wallet['closing'].' for '.$day],
    ] as $card)
        <div class="col-lg-4"><div class="card h-100"><div class="card-body">
            <h5>{{ $card[1] }}</h5>
            <p>{{ $card[2] }}</p>
            <a class="btn btn-outline-success btn-sm" href="{{ route('userReportDownloadFile', ['report' => $card[0], 'format' => 'xls', 'date' => $day, 'month' => $month]) }}">Excel</a>
            <a class="btn btn-outline-danger btn-sm" href="{{ route('userReportDownloadFile', ['report' => $card[0], 'format' => 'pdf', 'date' => $day, 'month' => $month]) }}">PDF</a>
        </div></div></div>
    @endforeach
</div>

<div class="row g-3 mt-1">
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <h5>Operator-wise Report</h5>
        <p class="text-muted">Recharge success and failed only, for {{ $day }}. MRP is the stored total.</p>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Operator</th><th>Status</th><th>Hits</th><th>MRP</th></tr></thead>
            <tbody>
                @forelse($operators as $row)
                    <tr><td>{{ $row->provider_name }}</td><td>{{ $row->status }}</td><td>{{ $row->hits }}</td><td>{{ number_format((float) $row->total_amount, 2) }}</td></tr>
                @empty
                    <tr><td colspan="4" class="text-muted text-center">No recharge rows.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        <a class="btn btn-outline-success btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'operator', 'format' => 'xls', 'date' => $day, 'month' => $month]) }}">Excel</a>
        <a class="btn btn-outline-danger btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'operator', 'format' => 'pdf', 'date' => $day, 'month' => $month]) }}">PDF</a>
    </div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <h5>Success / Failure Report</h5>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Type</th><th>Status</th><th>Hits</th><th>MRP</th></tr></thead>
            <tbody>
                @foreach($statuses as $row)
                    <tr><td>{{ $row['type'] }}</td><td>{{ $row['status'] }}</td><td>{{ $row['hits'] }}</td><td>{{ number_format($row['amount'], 2) }}</td></tr>
                @endforeach
            </tbody>
        </table></div>
        <a class="btn btn-outline-success btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'status', 'format' => 'xls', 'date' => $day, 'month' => $month]) }}">Excel</a>
        <a class="btn btn-outline-danger btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'status', 'format' => 'pdf', 'date' => $day, 'month' => $month]) }}">PDF</a>
    </div></div></div>
</div>

<div class="row g-3 mt-1">
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <h5>Commission Report</h5>
        <p>Recharge commission {{ number_format($commission['recharge'], 2) }}</p>
        <p>Credited {{ number_format($commission['credited'], 2) }}</p>
        <p>Reversed {{ number_format($commission['reversed'], 2) }}</p>
        <p><strong>{{ $commission['net'] < 0 ? 'Loss' : 'Net' }} {{ number_format($commission['net'], 2) }}</strong></p>
        <a class="btn btn-outline-primary btn-sm" href="{{ url('users/user-reports/profit-report') }}">Open Profit Report</a>
        <a class="btn btn-outline-success btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'commission', 'format' => 'xls', 'date' => $day, 'month' => $month]) }}">Excel</a>
        <a class="btn btn-outline-danger btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'commission', 'format' => 'pdf', 'date' => $day, 'month' => $month]) }}">PDF</a>
    </div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <h5>GST Invoice</h5>
        <p class="text-muted">These are issued service-fee invoices for {{ $monthFrom }} to {{ $monthTo }}. A recharge receipt is not a GST invoice, and this page does not create one.</p>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Invoice</th><th>Date</th><th>Total</th><th>PDF</th></tr></thead>
            <tbody>
                @forelse($invoices as $row)
                    <tr>
                        <td>{{ $row->invoice_number }}</td>
                        <td>{{ $row->invoice_date }}</td>
                        <td>{{ number_format((float) $row->grand_total, 2) }}</td>
                        <td><a href="{{ route('userInvoicePdf', $row->id) }}">PDF</a></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-muted text-center">No issued GST invoice in this month.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        <a class="btn btn-outline-primary btn-sm" href="{{ route('userPaymentReceipts') }}">Open receipts</a>
        <a class="btn btn-outline-success btn-sm" href="{{ route('userReportDownloadFile', ['report' => 'gst', 'format' => 'xls', 'date' => $day, 'month' => $month]) }}">Excel</a>
    </div></div></div>
</div>
@endsection
