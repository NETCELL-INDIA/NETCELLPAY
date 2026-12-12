@extends('layouts.master')
@section('title') {{ $title }} @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') {{ $title }} @endslot
@endcomponent

<div class="alert alert-info py-2 mb-3">
    @if($mode === 'profit')
        <strong>Profit Report</strong> — commission earned and money received for the selected dates. Tap a card to open the list.
    @else
        <strong>Daybook</strong> — Success, Pending, Failed, Refund, Commission and Money Received. Tap a card to open the list.
    @endif
    Opening balance: <strong id="opening_balance">—</strong>
    &nbsp;&nbsp; Closing balance: <strong id="closing_balance">—</strong>
    &nbsp;&nbsp; Wallet balance: <strong id="wallet_balance">—</strong>
</div>

<div class="card mb-3">
    <div class="card-body">
        <div class="row gy-3">
            <div class="col-md-3">
                <label class="form-label mb-0">From Date</label>
                <input type="date" id="from_date" class="form-control" value="{{ \Carbon\Carbon::today()->format('Y-m-d') }}">
            </div>
            <div class="col-md-3">
                <label class="form-label mb-0">To Date</label>
                <input type="date" id="to_date" class="form-control" value="{{ \Carbon\Carbon::today()->format('Y-m-d') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0">Order Id</label>
                <input type="text" id="order_id" class="form-control" placeholder="Order Id">
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0">Number</label>
                <input type="text" id="number" class="form-control" placeholder="Number">
            </div>
            <div class="col-md-2 d-flex align-items-end gap-2">
                <button type="button" class="btn btn-primary" id="search_btn">Search</button>
                <button type="button" class="btn btn-success" id="download_btn">Download</button>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3" id="summary_cards"></div>

<div class="card">
    <div class="card-header">
        <h4 class="card-title mb-0" id="rows_title">Select a card</h4>
    </div>
    <div class="card-body" id="rows_result">
        <h4 class="text-center text-secondary my-3">Tap a card to see the transactions.</h4>
    </div>
</div>
@endsection
@section('script')
<script>
var reportMode = @json($mode);
var activeCategory = '';

function reportQuery(page) {
    return {
        _token: '{{ csrf_token() }}',
        mode: reportMode,
        from_date: $('#from_date').val(),
        to_date: $('#to_date').val(),
        order_id: $('#order_id').val(),
        number: $('#number').val(),
        category: activeCategory,
        page: page || 1,
        limit: 20
    };
}

function loadSummary() {
    $('#search_btn').prop('disabled', true).text('Loading...');
    $.post('{{ route('daybookReportsSummary') }}', reportQuery(1), function (res) {
        $('#opening_balance').text('₹ ' + (res.opening_balance || '0.00'));
        $('#closing_balance').text('₹ ' + (res.closing_balance || '0.00'));
        $('#wallet_balance').text('₹ ' + (res.balance || '0.00'));
        var html = '';
        (res.cards || []).forEach(function (card) {
            var on = card.key === activeCategory ? ' border-primary' : '';
            html += '<div class="col-md-4 col-xl-2"><button type="button" class="card h-100 w-100 text-start summary-card' + on + '" data-key="' + card.key + '" data-label="' + card.label + '">';
            html += '<div class="card-body"><div class="text-muted small">' + card.label + '</div>';
            html += '<div class="fs-5 fw-semibold">₹ ' + card.amount + '</div>';
            html += '<div class="small text-muted">' + card.hint + '</div></div></button></div>';
        });
        $('#summary_cards').html(html);
    }).fail(function () {
        $('#summary_cards').html('<div class="col-12 text-danger">Unable to load totals.</div>');
    }).always(function () {
        $('#search_btn').prop('disabled', false).text('Search');
    });
}

function loadRows(page) {
    if (!activeCategory) {
        $('#rows_title').text('Select a card');
        $('#rows_result').html('<h4 class="text-center text-secondary my-3">Tap a card to see the transactions.</h4>');
        return;
    }
    $.post('{{ route('daybookReportsRows') }}', reportQuery(page), function (html) {
        $('#rows_result').html(html);
    }).fail(function () {
        $('#rows_result').html('<div class="text-danger">Unable to load the list.</div>');
    });
}

$('#search_btn').on('click', function () {
    loadSummary();
    loadRows(1);
});
$('#from_date, #to_date').on('change', function () {
    loadSummary();
    loadRows(1);
});

$('#download_btn').on('click', function () {
    var q = new URLSearchParams({
        mode: reportMode,
        from_date: $('#from_date').val() || '',
        to_date: $('#to_date').val() || '',
        order_id: $('#order_id').val() || '',
        number: $('#number').val() || '',
        category: activeCategory || ''
    });
    var url = reportMode === 'profit'
        ? '{{ route('profitReportsDownload') }}'
        : '{{ route('daybookReportsDownload') }}';
    window.location = url + '?' + q.toString();
});

$(document).on('click', '.summary-card', function () {
    activeCategory = $(this).data('key');
    $('#rows_title').text($(this).data('label'));
    $('.summary-card').removeClass('border-primary');
    $(this).addClass('border-primary');
    loadRows(1);
});

$(document).on('click', '.db-page', function () {
    loadRows($(this).data('page'));
});

loadSummary();
</script>
@endsection
