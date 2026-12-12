@extends('layouts.master')
@section('title') {{ $title }} @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') {{ $title }} @endslot
@endcomponent
<div class="card">
    <div class="card-body">
        <div class="row gy-3 mb-3">
            <div class="col-md-2"><label class="form-label mb-0">From</label><input type="date" id="from_date" class="form-control" value="{{ \Carbon\Carbon::today()->format('Y-m-d') }}"></div>
            <div class="col-md-2"><label class="form-label mb-0">To</label><input type="date" id="to_date" class="form-control" value="{{ \Carbon\Carbon::today()->format('Y-m-d') }}"></div>
            <div class="col-md-2"><label class="form-label mb-0">Order</label><input type="text" id="order_id" class="form-control"></div>
            <div class="col-md-2"><label class="form-label mb-0">Number</label><input type="text" id="number" class="form-control"></div>
            <div class="col-md-2"><label class="form-label mb-0">Status</label>
                <select id="status" class="form-select">
                    <option value="">All</option>
                    <option value="Success">Success</option>
                    <option value="Failed">Failed</option>
                    <option value="Pending">Pending</option>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end gap-2">
                <button class="btn btn-primary" id="load_btn" type="button">Search</button>
                @if(!empty($downloadRoute))
                    <button class="btn btn-success" id="download_btn" type="button">CSV</button>
                    <button class="btn btn-outline-success" id="excel_btn" type="button">Excel</button>
                @endif
            </div>
        </div>
        <div id="report_result"></div>
    </div>
</div>
@endsection
@section('script')
<script>
function loadReport(page) {
    $.post('{{ route($listRoute) }}', {
        _token: '{{ csrf_token() }}',
        page: page || 1,
        limit: 20,
        from_date: $('#from_date').val(),
        to_date: $('#to_date').val(),
        order_id: $('#order_id').val(),
        number: $('#number').val(),
        status: $('#status').val()
    }, function (html) {
        $('#report_result').html(html);
    }).fail(function () {
        $('#report_result').html('<div class="text-danger">Unable to load report.</div>');
    });
}
$('#load_btn').on('click', function () { loadReport(1); });
$('#from_date, #to_date').on('change', function () { loadReport(1); });
@if(!empty($downloadRoute))
$('#download_btn').on('click', function () {
    var q = new URLSearchParams({
        from_date: $('#from_date').val() || '',
        to_date: $('#to_date').val() || '',
        order_id: $('#order_id').val() || '',
        number: $('#number').val() || '',
        status: $('#status').val() || ''
    });
    window.location = '{{ route($downloadRoute) }}?' + q.toString();
});
$('#excel_btn').on('click', function () {
    var q = new URLSearchParams({
        from_date: $('#from_date').val() || '',
        to_date: $('#to_date').val() || '',
        order_id: $('#order_id').val() || '',
        number: $('#number').val() || '',
        status: $('#status').val() || '',
        format: 'xls'
    });
    window.location = '{{ route($downloadRoute) }}?' + q.toString();
});
@endif
loadReport(1);
</script>
@endsection
