@extends('layouts.master')

@php $manualOnly = !empty($manualOnly); @endphp
@section('title') {{ $manualOnly ? 'Manual Recharge Report' : 'Recharge Report' }} @endsection

@section('css')
<link href="{{ admin_asset('assets/libs/select2/css/select2.min.css') }}" rel="stylesheet" />
@endsection

@section('content')
<div class="recharge-report-page">

@component('components.breadcrumb')
@slot('li_1') Reports @endslot
@slot('title') {{ $manualOnly ? 'Manual Recharge Report' : 'Recharge Report' }} @endslot
@endcomponent

<div class="card recharge-filter-card">
    <div class="card-header align-items-center d-flex">
        <h4 class="card-title mb-0 flex-grow-1">Filters</h4>
        <span class="recharge-filter-hint">Confirm dates, then Search</span>
    </div>
    <div class="card-body">
        <form id="rechargeFilterForm" onsubmit="return false;">
            <div class="recharge-filter-grid">
                <div class="recharge-filter-field recharge-filter-field--xs">
                    <label class="form-label" for="show">Show</label>
                    <select class="form-select form-select-sm" id="show" name="show" autocomplete="off">
                        <option value="10" selected>10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
                <div class="recharge-filter-field">
                    <label class="form-label" for="from_date">From</label>
                    <input type="date" class="form-control form-control-sm" id="from_date" name="from_date" value="{{ \Carbon\Carbon::today()->subYear()->format('Y-m-d') }}" autocomplete="off">
                </div>
                <div class="recharge-filter-field">
                    <label class="form-label" for="to_date">To</label>
                    <input type="date" class="form-control form-control-sm" id="to_date" name="to_date" value="{{ \Carbon\Carbon::today()->format('Y-m-d') }}" autocomplete="off">
                </div>
                <div class="recharge-filter-field">
                    <label class="form-label" for="api_id">API</label>
                    <select class="form-select form-select-sm" id="api_id" name="api_id" autocomplete="off">
                        <option value="">All APIs</option>
                        @foreach($apis as $a)
                            <option value="{{ $a->id }}">{{ $a->api_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="recharge-filter-field recharge-filter-field--user">
                    <div class="recharge-filter-label-row">
                        <span class="form-label" id="user_id_label">User / Client</span>
                        <label class="recharge-child-check" for="include_child">
                            <input class="form-check-input" type="checkbox" id="include_child" name="include_child" value="1" autocomplete="off">
                            <span>Include child</span>
                        </label>
                    </div>
                    <select class="form-select form-select-sm" id="user_id" name="user_id" autocomplete="off" aria-labelledby="user_id_label">
                        <option value="">Search user...</option>
                    </select>
                </div>
                <div class="recharge-filter-field">
                    <label class="form-label" for="service_id">Service</label>
                    <select class="form-select form-select-sm" id="service_id" name="service_id" autocomplete="off">
                        <option value="">All</option>
                        @foreach($services as $s)
                            <option value="{{ $s->id }}">{{ strtoupper($s->service_name) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="recharge-filter-field">
                    <label class="form-label" for="provider_id">Operator</label>
                    <select class="form-select form-select-sm" id="provider_id" name="provider_id" autocomplete="off">
                        <option value="">All</option>
                        @foreach($providers as $p)
                            <option value="{{ $p->id }}" data-service="{{ $p->service_id }}">{{ $p->provider_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="recharge-filter-field">
                    <label class="form-label" for="filter_status">Status</label>
                    <select class="form-select form-select-sm" id="filter_status" name="filter_status" autocomplete="off">
                        <option value="">All</option>
                        <option value="Success">SUCCESS</option>
                        <option value="Pending">PENDING</option>
                        <option value="Failure">FAILURE</option>
                        <option value="Refunded">REFUNDED</option>
                    </select>
                </div>
                <div class="recharge-filter-field recharge-filter-field--search">
                    <label class="form-label" for="search_text">Search</label>
                    <input type="text" class="form-control form-control-sm" id="search_text" name="search_text" placeholder="Number / Ref / Operator ID / Client ID" autocomplete="off">
                </div>
                <div class="recharge-filter-field recharge-filter-field--actions">
                    <span class="form-label d-block">&nbsp;</span>
                    <div class="recharge-filter-actions">
                        <button type="button" class="btn btn-primary" id="btnSearch">
                            <i class="ri-search-line"></i> Search
                        </button>
                        <button type="button" class="btn btn-success" id="btnDownload">
                            <i class="ri-download-line"></i> CSV
                        </button>
                    </div>
                </div>
            </div>
            <input type="hidden" id="circle_id" name="circle_id" value="" autocomplete="off">
            <input type="hidden" id="amount" name="amount" value="" autocomplete="off">
            <input type="hidden" id="mode" name="mode" value="{{ $manualOnly ? 'Manual' : '' }}" autocomplete="off">
            <input type="hidden" id="tbl_type" name="tbl_type" value="0" autocomplete="off">
        </form>
    </div>
</div>

<div class="card recharge-list-card">
    <div class="card-header align-items-center d-flex py-2">
        <h4 class="card-title mb-0 flex-grow-1">{{ $manualOnly ? 'Manual Transactions' : 'Transactions' }}</h4>
    </div>
    <div class="card-body py-2 px-3">
        <div class="recharge-summary" id="summaryPills">
            <button type="button" class="recharge-summary__item recharge-summary__item--success" data-status="Success">SUCCESS: 0.00 (0)</button>
            <span class="recharge-summary__item recharge-summary__item--commission">COMMISSION: 0.00</span>
            <button type="button" class="recharge-summary__item recharge-summary__item--pending" data-status="Pending">PENDING: 0.00 (0)</button>
            <button type="button" class="recharge-summary__item recharge-summary__item--failure" data-status="Failure">FAILURE: 0.00 (0)</button>
            <button type="button" class="recharge-summary__item recharge-summary__item--refunded" data-status="Refunded">REFUNDED: 0.00 (0)</button>
        </div>

        <div class="table-responsive recharge-list-table-wrap">
            <table class="table table-sm table-hover recharge-list-table mb-0" id="rechargeTable">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Date</th>
                        <th>User</th>
                        <th>Operator</th>
                        <th>State</th>
                        <th>Number</th>
                        <th class="text-end">Amount</th>
                        <th class="text-end">Commission</th>
                        <th class="text-end">Debit</th>
                        <th class="text-end">Balance</th>
                        <th>Status</th>
                        <th>API</th>
                        <th>IDs</th>
                        <th>Mode</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="rechargeBody">
                    <tr><td colspan="15" class="text-center text-muted py-3">No data available</td></tr>
                </tbody>
            </table>
        </div>

        <div class="recharge-list-footer">
            <span id="pageInfo" class="recharge-list-count">Showing 0 to 0 of 0 entries</span>
            <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-secondary" id="btnPrev">Prev</button>
                <button type="button" class="btn btn-outline-secondary" id="btnNext">Next</button>
            </div>
        </div>
    </div>
</div>

</div>

{{-- Complaint Modal --}}
<div id="complaintModal" class="modal" tabindex="-1" aria-hidden="true" style="display: none;">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="complaintModalLabel"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="cs_id" name="cs_id" value="" autocomplete="off">
                <table class="table table-bordered border-secondary table-nowrap">
                    <tbody>
                        <tr><th>Request ID :</th><td><span class="text-info" id="cs_request_id"></span></td></tr>
                        <tr><th>Date & Time :</th><td><span class="text-info" id="cs_created_at"></span></td></tr>
                        <tr><th>Status :</th><td><span class="text-info" id="cs_status"></span></td></tr>
                        <tr><th>Subject :</th><td><span class="text-info" id="cs_subject"></span></td></tr>
                    </tbody>
                </table>
                <div class="mb-3">
                    <label class="form-label" for="cs_remark">Remark : <span class="text-danger">*</span></label>
                    <textarea id="cs_remark" name="cs_remark" class="form-control" required autocomplete="off"></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="csu_status">Status : <span class="text-danger">*</span></label>
                    <select class="form-select" id="csu_status" name="csu_status" autocomplete="off">
                        <option value="">Select Status</option>
                        <option value="Under Review">Under Review</option>
                        <option value="Sloved">Sloved</option>
                        <option value="Closed">Closed</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary" id="complaint_now_btn" onclick="complaintSubmit()">Submit</button>
            </div>
        </div>
    </div>
</div>

{{-- Edit Status Modal --}}
<div id="editStatusModal" class="modal" tabindex="-1" aria-hidden="true" style="display: none;">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="editStatusModalLabel"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="es_id" name="es_id" value="" autocomplete="off">
                <div id="es_details" class="border rounded bg-light px-3 py-2 mb-3">
                    <div class="fw-semibold fs-5 text-primary mb-1" id="es_detail_number">-</div>
                    <div class="small text-muted mb-0" id="es_detail_meta"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="es_operator_id">Operator Id : <span class="text-danger">*</span></label>
                    <input type="text" id="es_operator_id" name="es_operator_id" class="form-control" required autocomplete="off">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="es_status">Status : <span class="text-danger">*</span></label>
                    <select class="form-select" id="es_status" name="es_status" autocomplete="off"></select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary" id="editStatus_now_btn" onclick="editStatusSubmit()">Submit</button>
            </div>
        </div>
    </div>
</div>

{{-- API Log Modal --}}
<div id="checkApiLogModal" class="modal" tabindex="-1" aria-hidden="true" style="display: none;">
    <div class="modal-dialog modal-fullscreen modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="checkApiLogModalLabel"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="api_log_data"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Check Callback Modal --}}
<div id="checkCallbackModal" class="modal" tabindex="-1" aria-hidden="true" style="display: none;">
    <div class="modal-dialog modal-fullscreen modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Check Callback</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="callback_check_data"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-warning d-none" id="btnResendPartnerCallback">Resend Partner Callback</button>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="{{ admin_asset('assets/libs/select2/js/select2.min.js') }}"></script>
<script>
var csrf = '{{ csrf_token() }}';
var currentPage = 1;
var lastPage = 1;

function filterPayload(extra) {
    return Object.assign({
        _token: csrf,
        show: $('#show').val(),
        page: currentPage,
        from_date: $('#from_date').val(),
        to_date: $('#to_date').val(),
        api_id: $('#api_id').val(),
        user_id: $('#user_id').val(),
        include_child: $('#include_child').is(':checked') ? 1 : 0,
        service_id: $('#service_id').val(),
        provider_id: $('#provider_id').val(),
        circle_id: $('#circle_id').val(),
        status: $('#filter_status').val(),
        search_text: $('#search_text').val(),
        amount: $('#amount').val(),
        mode: $('#mode').val(),
        manual_only: {{ $manualOnly ? '1' : '0' }},
        tbl_type: $('#tbl_type').val()
    }, extra || {});
}

function renderSummary(s) {
    var active = $('#filter_status').val() || '';
    function pill(cls, status, label, text) {
        var on = active === status ? ' is-active' : '';
        return '<button type="button" class="recharge-summary__item ' + cls + on + '" data-status="' + status + '">' +
            label + ': ' + text + '</button>';
    }
    $('#summaryPills').html(
        pill('recharge-summary__item--success', 'Success', 'SUCCESS', (s.success_amt || '0.00') + ' (' + (s.success_cnt || 0) + ')') +
        '<span class="recharge-summary__item recharge-summary__item--commission">COMMISSION: ' + (s.success_com || '0.00') + '</span>' +
        pill('recharge-summary__item--pending', 'Pending', 'PENDING', (s.pending_amt || '0.00') + ' (' + (s.pending_cnt || 0) + ')') +
        pill('recharge-summary__item--failure', 'Failure', 'FAILURE', (s.failure_amt || '0.00') + ' (' + (s.failure_cnt || 0) + ')') +
        pill('recharge-summary__item--refunded', 'Refunded', 'REFUNDED', (s.refunded_amt || '0.00') + ' (' + (s.refunded_cnt || 0) + ')')
    );
}

function fetchAllSearch() {
    $('#rechargeBody').html('<tr><td colspan="15" class="text-center text-muted py-4">Loading...</td></tr>');
    $.ajax({
        url: '{{ route("rechargeReportsListModern") }}',
        method: 'POST',
        dataType: 'json',
        data: filterPayload(),
        success: function (res) {
            if (!res || res.type !== 'success') {
                $('#rechargeBody').html('<tr><td colspan="15" class="text-center text-danger">Failed to load</td></tr>');
                return;
            }
            $('#rechargeBody').html(res.rows);
            renderSummary(res.summary || {});
            var p = res.pagination || {};
            currentPage = p.page || 1;
            lastPage = p.last_page || 1;
            $('#pageInfo').text('Showing ' + (p.from || 0) + ' to ' + (p.to || 0) + ' of ' + (p.total || 0) + ' entries');
            $('#btnPrev').prop('disabled', currentPage <= 1);
            $('#btnNext').prop('disabled', currentPage >= lastPage);
        },
        error: function () {
            $('#rechargeBody').html('<tr><td colspan="15" class="text-center text-danger">Failed to load</td></tr>');
        }
    });
}

function downloadCsv() {
    var form = $('<form>', { method: 'POST', action: '{{ route("rechargeReportsDownloadModern") }}' });
    var data = filterPayload();
    $.each(data, function (k, v) {
        form.append($('<input>', { type: 'hidden', name: k, value: v }));
    });
    $('body').append(form);
    form.submit();
    form.remove();
}

function editStatus(id, status, operator_id, meta) {
    $('#es_id').val(id);
    $('#es_operator_id').val(operator_id || '');
    var current = status || '';
    if (current === 'Failure') current = 'Failed';
    if (current === 'Under Process' || current === 'Under Proces') current = 'Pending';
    var opts = [
        { v: 'Pending', t: 'PENDING' },
        { v: 'Success', t: 'SUCCESS' },
        { v: 'Failed', t: 'FAILURE' }
    ];
    var html = '';
    opts.forEach(function (o) {
        html += '<option value="' + o.v + '"' + (current === o.v ? ' selected' : '') + '>' + o.t + '</option>';
    });
    $('#es_status').html(html);

    meta = meta || {};
    var number = meta.number || '-';
    $('#es_detail_number').text(number);
    var parts = [];
    if (meta.order_id) parts.push('Order: ' + meta.order_id);
    if (meta.row_id) parts.push('#' + meta.row_id);
    if (meta.amount !== undefined && meta.amount !== '') parts.push('Amount: ₹' + meta.amount);
    if (meta.provider) parts.push('Operator: ' + meta.provider);
    if (meta.circle) parts.push('State: ' + meta.circle);
    if (meta.user) parts.push('User: ' + meta.user);
    if (meta.api) parts.push('API: ' + meta.api);
    if (meta.date) parts.push(meta.date);
    $('#es_detail_meta').text(parts.join(' · '));

    $('#editStatusModalLabel').text('Edit Status — ' + number);
    $('#editStatusModal').modal('show');
}

$(document).on('click', '.btn-edit-status', function (e) {
    e.preventDefault();
    var $el = $(this);
    var metaRaw = $el.attr('data-meta') || '{}';
    var meta = {};
    try { meta = JSON.parse(metaRaw); } catch (err) { meta = {}; }
    editStatus(
        $el.attr('data-id'),
        $el.attr('data-status'),
        $el.attr('data-operator-id'),
        meta
    );
});

function editStatusSubmit() {
    var id = $('#es_id').val();
    var operator_id = $('#es_operator_id').val();
    var status = $('#es_status').val();
    if (!status) {
        if (typeof Error_Msg === 'function') Error_Msg('Error', 'Please select status.', 'error');
        return;
    }
    $('#editStatus_now_btn').text('Please wait...').prop('disabled', true);
    $.ajax({
        url: '{{ route("updateStatus") }}',
        method: 'post',
        data: { id: id, operator_id: operator_id, status: status, _token: csrf },
        success: function (data) {
            $('#editStatus_now_btn').text('Submit').prop('disabled', false);
            if (data.type == 'success') {
                $('#editStatusModal').modal('hide');
                if (typeof Error_Msg === 'function') Error_Msg('Success', data.message, 'success');
                fetchAllSearch();
            } else if (typeof Error_Msg === 'function') {
                Error_Msg('Error', data.message || 'Failed', 'error');
            }
        },
        error: function () {
            $('#editStatus_now_btn').text('Submit').prop('disabled', false);
            if (typeof Error_Msg === 'function') Error_Msg('Oops...', 'Something went wrong!', 'error');
        }
    });
}

function complaintSubmit() {
    var id = $('#cs_id').val();
    var remark = $('#cs_remark').val();
    var status = $('#csu_status').val();
    $('#complaint_now_btn').text('Please wait...').prop('disabled', true);
    $.ajax({
        url: '{{ route("updateComplaint") }}',
        method: 'post',
        data: { id: id, remark: remark, status: status, _token: csrf },
        success: function (data) {
            $('#complaint_now_btn').text('Submit').prop('disabled', false);
            if (data.type == 'success') {
                $('#complaintModal').modal('hide');
                if (typeof Error_Msg === 'function') Error_Msg('Success', data.message, 'success');
                fetchAllSearch();
            } else if (typeof Error_Msg === 'function') {
                Error_Msg('Error', data.message || 'Failed', 'error');
            }
        },
        error: function () {
            $('#complaint_now_btn').text('Submit').prop('disabled', false);
        }
    });
}

$(function () {
    var urlParams = new URLSearchParams(window.location.search);
    if (urlParams.has('status')) {
        $('#filter_status').val(urlParams.get('status'));
    }

    var $userSelect = $('#user_id');
    if ($userSelect.length && !$userSelect.hasClass('select2-hidden-accessible')) {
        $userSelect.select2({
            placeholder: 'Search user...',
            allowClear: true,
            width: '100%',
            dropdownParent: $('.recharge-report-page'),
            ajax: {
                url: '{{ route("generalRoutingsSearchUsers") }}',
                dataType: 'json',
                delay: 250,
                data: function (params) { return { q: params.term || '' }; },
                processResults: function (data) {
                    return { results: (data && data.results) ? data.results : [] };
                }
            }
        });
        $userSelect.on('select2:open', function () {
            var $field = $('.select2-container--open .select2-search__field');
            if ($field.length) {
                $field.attr({
                    id: 'user_id_search',
                    name: 'user_id_search',
                    autocomplete: 'off',
                    'aria-label': 'Search user'
                });
            }
        });
    }

    $('#service_id').on('change', function () {
        var sid = $(this).val();
        $('#provider_id option').each(function () {
            var optSid = $(this).data('service');
            if (!$(this).val()) { $(this).show(); return; }
            if (!sid || String(optSid) === String(sid)) $(this).show();
            else $(this).hide();
        });
        $('#provider_id').val('');
    });

    $(document).on('click', '#summaryPills [data-status]', function () {
        var st = $(this).attr('data-status') || '';
        if ($('#filter_status').val() === st) {
            $('#filter_status').val('');
        } else {
            $('#filter_status').val(st);
        }
        currentPage = 1;
        fetchAllSearch();
    });
    $('#filter_status').on('change', function () { currentPage = 1; fetchAllSearch(); });
    $('#btnSearch').on('click', function () { currentPage = 1; fetchAllSearch(); });
    $('#btnDownload').on('click', downloadCsv);
    $('#btnPrev').on('click', function () { if (currentPage > 1) { currentPage--; fetchAllSearch(); } });
    $('#btnNext').on('click', function () { if (currentPage < lastPage) { currentPage++; fetchAllSearch(); } });
    $('#show').on('change', function () { currentPage = 1; fetchAllSearch(); });

    $(document).on('click', '.editComplaint', function (e) {
        e.preventDefault();
        var id = $(this).attr('id');
        $.ajax({
            url: '{{ route("getComplaint") }}',
            method: 'post',
            data: { id: id, _token: csrf },
            success: function (data) {
                if (data.error == 0) {
                    $('#cs_request_id').text(data.data.request_id);
                    $('#cs_created_at').text(data.data.created_at);
                    $('#cs_status').text(data.data.status);
                    $('#cs_subject').text(data.data.subject);
                    $('#cs_id').val(data.data.id);
                    $('#complaintModalLabel').text('Edit Complaint');
                    $('#complaintModal').modal('show');
                }
            }
        });
    });

    $(document).on('click', '.checkApilog', function (e) {
        e.preventDefault();
        var id = $(this).attr('id');
        $.ajax({
            url: '{{ route("checkApiLog") }}',
            method: 'post',
            data: { _token: csrf, id: id },
            success: function (res) {
                if (res.type == 'success') {
                    $('#api_log_data').html(res.html || '<p class="text-muted">No logs</p>');
                    $('#checkApiLogModalLabel').text('API Log');
                    $('#checkApiLogModal').modal('show');
                } else if (typeof Error_Msg === 'function') {
                    Error_Msg('API Log', res.message || 'No logs', 'error');
                } else {
                    alert(res.message || 'No logs');
                }
            }
        });
    });

    var callbackReportId = 0;
    $(document).on('click', '.checkCallback', function (e) {
        e.preventDefault();
        var reportId = $(this).data('report-id') || $(this).attr('data-report-id');
        var orderId = $(this).data('order-id') || $(this).attr('id') || '';
        callbackReportId = reportId || 0;
        $('#btnResendPartnerCallback').addClass('d-none').prop('disabled', false).text('Resend Partner Callback');
        $('#callback_check_data').html('<p class="text-muted mb-0">Loading...</p>');
        $('#checkCallbackModal').modal('show');
        $.ajax({
            url: '{{ route("checkCallback") }}',
            method: 'post',
            data: { _token: csrf, id: reportId || orderId, report_id: reportId },
            success: function (res) {
                if (res.type == 'success') {
                    $('#callback_check_data').html(res.html || '<p class="text-muted">No callback data</p>');
                    callbackReportId = res.report_id || callbackReportId;
                    if (res.can_resend_partner) {
                        $('#btnResendPartnerCallback').removeClass('d-none');
                    }
                } else {
                    $('#callback_check_data').html('<p class="text-danger">' + (res.message || 'Failed') + '</p>');
                }
            },
            error: function () {
                $('#callback_check_data').html('<p class="text-danger">Failed to load callback details</p>');
            }
        });
    });

    $('#btnResendPartnerCallback').on('click', function () {
        if (!callbackReportId) {
            alert('Invalid transaction');
            return;
        }
        if (!confirm('Resend partner callback for this transaction?')) return;
        var $btn = $(this);
        $btn.prop('disabled', true).text('Sending...');
        $.ajax({
            url: '{{ route("resendPartnerCallback") }}',
            method: 'post',
            data: { _token: csrf, report_id: callbackReportId },
            success: function (res) {
                $btn.prop('disabled', false).text('Resend Partner Callback');
                alert(res.message || (res.type === 'success' ? 'Done' : 'Failed'));
                if (res.type === 'success') {
                    $('.checkCallback[data-report-id="' + callbackReportId + '"]').trigger('click');
                }
            },
            error: function (xhr) {
                $btn.prop('disabled', false).text('Resend Partner Callback');
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Failed';
                alert(msg);
            }
        });
    });

    fetchAllSearch();
});
</script>
@endsection
