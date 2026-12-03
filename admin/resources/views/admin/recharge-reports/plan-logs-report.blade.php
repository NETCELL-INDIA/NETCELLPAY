@extends('layouts.master')
@section('title') Plan Logs Report @endsection
@section('css')
<style>
.badge-pill-stat{display:inline-flex;align-items:center;gap:.35rem;min-width:120px;padding:8px 14px;border-radius:999px;font-weight:600;border:2px solid;margin:0 6px 8px 0;background:#fff;font-size:.85rem}
.stat-all{color:#0f766e;border-color:#0f766e}
.stat-plans{color:#2563eb;border-color:#2563eb}
.stat-roffer{color:#7c3aed;border-color:#7c3aed}
.stat-hlr{color:#b45309;border-color:#b45309}
.stat-dth{color:#be123c;border-color:#be123c}
.date-chip{border:1px solid #dbe3ef;background:#f8fafc;border-radius:999px;padding:.25rem .7rem;font-size:.78rem;font-weight:600;cursor:pointer}
.date-chip:hover,.date-chip.active{background:#ecfdf5;border-color:#99f6e4;color:#065f46}
.type-badge{display:inline-block;padding:.2rem .55rem;border-radius:999px;font-size:.72rem;font-weight:700}
.type-plans{background:#dbeafe;color:#1d4ed8}
.type-roffer{background:#ede9fe;color:#6d28d9}
.type-hlr{background:#ffedd5;color:#c2410c}
.type-dth{background:#ffe4e6;color:#be123c}
.type-other{background:#e2e8f0;color:#334155}
.plan-log-pre{background:#0f172a;color:#e2e8f0;border-radius:.65rem;padding:.85rem 1rem;white-space:pre-wrap;word-break:break-word;font-size:.78rem;max-height:42vh;overflow:auto;margin:0}
.np-filter-row{display:flex;flex-wrap:wrap;gap:.75rem;align-items:end}
.np-filter-row > div{min-width:140px}
#body td{vertical-align:middle}
</style>
@endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Recharge Reports @endslot
@slot('title') Plan Logs Report @endslot
@endcomponent

<div class="card">
    <div class="card-body">
        <p class="text-muted small mb-2 mb-md-3">
            Plans, R-Offer, HLR / Mobile check and DTH info API request logs.
            Dedicated R-Offer report: <a href="{{ url('admin/recharge-reports/r-offer-report') }}">R-Offer Report</a>.
        </p>
        <div class="np-filter-row">
            <div>
                <label class="form-label mb-0" for="from_date">Date</label>
                <input type="date" class="form-control" id="from_date" name="from_date" value="{{ $defaultDate }}" autocomplete="off">
                <div class="mt-1 d-flex flex-wrap gap-1">
                    <button type="button" class="date-chip" data-offset="0">Today</button>
                    <button type="button" class="date-chip" data-offset="-1">Yesterday</button>
                </div>
            </div>
            <div>
                <label class="form-label mb-0" for="type">Type</label>
                <select class="form-select" id="type" name="type" autocomplete="off">
                    <option value="All">All Types</option>
                    <option value="Plans">Plans</option>
                    <option value="Roffer">Roffer</option>
                    <option value="CHECK_MOBILE">HLR / Mobile</option>
                    <option value="DTH">DTH</option>
                </select>
            </div>
            <div style="min-width:200px;flex:1">
                <label class="form-label mb-0" for="number">Search</label>
                <input type="text" class="form-control" id="number" name="number" placeholder="Txn / mobile / request text" autocomplete="off">
            </div>
            <div>
                <label class="form-label mb-0" for="show">Show</label>
                <select class="form-select" id="show" name="show" autocomplete="off">
                    <option value="10" selected>10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-success" id="btnSearch"><i class="ri-search-line me-1"></i> Search</button>
                <button type="button" class="btn btn-soft-secondary" id="btnRefresh" title="Refresh"><i class="ri-refresh-line"></i></button>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header bg-primary d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h6 class="mb-0 text-white">List of Requests</h6>
        <span class="badge bg-light text-dark" id="fallbackNote" style="display:none">Showing all API logs for this date</span>
    </div>
    <div class="card-body">
        <div class="mb-3" id="summaryPills">
            <span class="badge-pill-stat stat-all">Total : 0</span>
            <span class="badge-pill-stat stat-plans">Plans : 0</span>
            <span class="badge-pill-stat stat-roffer">Roffer : 0</span>
            <span class="badge-pill-stat stat-hlr">HLR : 0</span>
            <span class="badge-pill-stat stat-dth">DTH : 0</span>
        </div>
        <div class="table-responsive">
            <table class="table table-bordered table-striped mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>TXN / ID</th>
                        <th>TYPE</th>
                        <th>REQUEST / RESPONSE</th>
                        <th>TIME</th>
                        <th>DIFF</th>
                        <th>ACTION</th>
                    </tr>
                </thead>
                <tbody id="body">
                    <tr><td colspan="6" class="text-center text-muted py-4">Loading...</td></tr>
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
            <div id="pageInfo" class="text-muted">Showing 0 to 0 of 0 entries</div>
            <div class="btn-group">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnPrev">Previous</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnNext">Next</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="logModal" tabindex="-1" aria-labelledby="logModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="logModalLabel">Request / Response</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="mb-0">Request</h6>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnCopyReq">Copy</button>
                </div>
                <pre id="logReq" class="plan-log-pre mb-3"></pre>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="mb-0">Response</h6>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnCopyRes">Copy</button>
                </div>
                <pre id="logRes" class="plan-log-pre"></pre>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script>
var csrf = '{{ csrf_token() }}';
var page = 1;
var last = 1;
var payloads = {};

function payload() {
    return {
        _token: csrf,
        show: $('#show').val(),
        page: page,
        from_date: $('#from_date').val(),
        type: $('#type').val(),
        number: $('#number').val()
    };
}

function pretty(text) {
    text = String(text || '');
    if (!text) return '';
    try {
        var obj = JSON.parse(text);
        return JSON.stringify(obj, null, 2);
    } catch (e) {
        return text;
    }
}

function copyText(text, label) {
    text = String(text || '');
    if (!text) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () {
            if (window.Swal) Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: label + ' copied', showConfirmButton: false, timer: 1200 });
        });
        return;
    }
    var ta = document.createElement('textarea');
    ta.value = text;
    document.body.appendChild(ta);
    ta.select();
    document.execCommand('copy');
    document.body.removeChild(ta);
}

function setLoading() {
    $('#body').html('<tr><td colspan="6" class="text-center text-muted py-4">Loading...</td></tr>');
}

function load() {
    setLoading();
    $.post('{{ route("planLogsReportList") }}', payload(), function (res) {
        $('#body').html(res.rows || '<tr><td colspan="6" class="text-center text-muted py-4">No data</td></tr>');
        payloads = res.payloads || {};
        var p = res.pagination || {};
        var s = res.summary || {};
        page = p.page || 1;
        last = p.last_page || 1;
        $('#pageInfo').text('Showing ' + (p.from || 0) + ' to ' + (p.to || 0) + ' of ' + (p.total || 0) + ' entries');
        $('#btnPrev').prop('disabled', page <= 1);
        $('#btnNext').prop('disabled', page >= last);
        $('#summaryPills').html(
            '<span class="badge-pill-stat stat-all">Total : ' + (s.total || 0) + '</span>' +
            '<span class="badge-pill-stat stat-plans">Plans : ' + (s.plans || 0) + '</span>' +
            '<span class="badge-pill-stat stat-roffer">Roffer : ' + (s.roffer || 0) + '</span>' +
            '<span class="badge-pill-stat stat-hlr">HLR : ' + (s.hlr || 0) + '</span>' +
            '<span class="badge-pill-stat stat-dth">DTH : ' + (s.dth || 0) + '</span>'
        );
        if (res.fallback) {
            $('#fallbackNote').show();
        } else {
            $('#fallbackNote').hide();
        }
    }, 'json').fail(function () {
        $('#body').html('<tr><td colspan="6" class="text-center text-danger py-4">Failed to load logs</td></tr>');
    });
}

function ymd(offsetDays) {
    var d = new Date();
    d.setDate(d.getDate() + offsetDays);
    var m = String(d.getMonth() + 1).padStart(2, '0');
    var day = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + m + '-' + day;
}

$('.date-chip').on('click', function () {
    $('.date-chip').removeClass('active');
    $(this).addClass('active');
    $('#from_date').val(ymd(parseInt($(this).data('offset'), 10) || 0));
    page = 1;
    load();
});

$('#btnSearch, #btnRefresh').on('click', function () { page = 1; load(); });
$('#show, #type').on('change', function () { page = 1; load(); });
$('#number').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); page = 1; load(); } });
$('#btnPrev').on('click', function () { if (page > 1) { page--; load(); } });
$('#btnNext').on('click', function () { if (page < last) { page++; load(); } });

$(document).on('click', '.btn-view-plan-log', function () {
    var id = String($(this).data('id') || '');
    var item = payloads[id] || { req: '', res: '' };
    $('#logReq').text(pretty(item.req));
    $('#logRes').text(pretty(item.res));
    $('#logModal').modal('show');
});

$('#btnCopyReq').on('click', function () { copyText($('#logReq').text(), 'Request'); });
$('#btnCopyRes').on('click', function () { copyText($('#logRes').text(), 'Response'); });

load();
</script>
@endsection
