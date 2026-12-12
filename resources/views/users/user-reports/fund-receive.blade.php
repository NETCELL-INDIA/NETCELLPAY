@extends('layouts.master')
@section('title') Fund Receive @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') Fund Receive @endslot
@endcomponent

<div class="alert alert-info py-2 mb-3">
    <strong>Fund Receive</strong> — wallet fund movement: Receive Money, Transfer Money, UPI Add Money, Self Money and Reverse.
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
            <div class="col-md-3">
                <label class="form-label mb-0">Order Id</label>
                <input type="text" id="order_id" class="form-control" placeholder="Order Id">
            </div>
            <div class="col-md-3 d-flex align-items-end gap-2">
                <button type="button" class="btn btn-primary" id="search_btn">Search</button>
                <button type="button" class="btn btn-success" id="download_btn">Download</button>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h4 class="card-title mb-0">Fund Receive</h4>
    </div>
    <div class="card-body" id="list_result">
        <h4 class="text-center text-secondary my-3">No records</h4>
    </div>
</div>
@endsection
@section('script')
<script>
function loadFund(page) {
    $('#search_btn').prop('disabled', true).text('Loading...');
    $.post('{{ route('fundReceiveReportsList') }}', {
        _token: '{{ csrf_token() }}',
        from_date: $('#from_date').val(),
        to_date: $('#to_date').val(),
        order_id: $('#order_id').val(),
        page: page || 1,
        limit: 20
    }, function (html) {
        $('#list_result').html(html);
    }).fail(function () {
        $('#list_result').html('<div class="text-danger">Unable to load fund receive.</div>');
    }).always(function () {
        $('#search_btn').prop('disabled', false).text('Search');
    });
}

$('#search_btn').on('click', function () { loadFund(1); });
$('#from_date, #to_date').on('change', function () { loadFund(1); });
$('#download_btn').on('click', function () {
    var q = new URLSearchParams({
        from_date: $('#from_date').val() || '',
        to_date: $('#to_date').val() || '',
        order_id: $('#order_id').val() || ''
    });
    window.location = '{{ route('fundReceiveReportsDownload') }}?' + q.toString();
});
$(document).on('click', '.fund-page', function () { loadFund($(this).data('page')); });
loadFund(1);
</script>
@endsection
