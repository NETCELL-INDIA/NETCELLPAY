@extends('layouts.master')

@section('title') Duplicate Recharge Blocks @endsection

@section('css')
<style>
.badge-pill-stat{display:inline-flex;align-items:center;gap:.35rem;min-width:120px;padding:8px 14px;border-radius:999px;font-weight:600;border:2px solid;margin:0 6px 8px 0;background:#fff;font-size:.85rem}
.stat-total{color:#0d6efd;border-color:#0d6efd}
.stat-today{color:#dc3545;border-color:#dc3545}
.stat-interval{color:#198754;border-color:#198754}
.np-filter-row{display:flex;flex-wrap:wrap;gap:12px;align-items:end}
.np-filter-row > div{min-width:140px}
</style>
@endsection

@section('content')
<div class="row">
    <div class="col-12">
        <div class="page-title-box d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h4 class="mb-1">Duplicate Recharge Prevention</h4>
                <p class="text-muted mb-0">FAILURE can be recharged immediately. Prevention time is shown only after SUCCESS.</p>
            </div>
            @if(admin_can('system.settings'))
                <a class="btn btn-outline-primary btn-sm" href="{{ URL::asset('admin/system-settings/system') }}">Edit Interval Setting</a>
            @endif
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <span class="badge-pill-stat stat-interval">Interval : {{ (int) $intervalMinutes }} min @if($intervalDisabled)(DISABLED)@endif</span>
        <span class="badge-pill-stat stat-total" id="sumTotal">Filtered : 0</span>
        <span class="badge-pill-stat stat-today" id="sumToday">Today : 0</span>
        <div class="small text-muted mt-2">FAILURE, FAILED, CANCELLED, REVERSED and Refund can be recharged immediately, with no prevention countdown. The Interval Recharge timer (1–30 minutes) is shown only when the previous matching recharge is SUCCESS. PENDING / PROCESSING stay blocked until the status is verified, without a countdown.</div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="np-filter-row mb-3">
            <div>
                <label class="form-label mb-0" for="from_date">From Date</label>
                <input type="date" class="form-control" id="from_date" value="{{ \Carbon\Carbon::today()->subDays(7)->format('Y-m-d') }}">
            </div>
            <div>
                <label class="form-label mb-0" for="to_date">To Date</label>
                <input type="date" class="form-control" id="to_date" value="{{ \Carbon\Carbon::today()->format('Y-m-d') }}">
            </div>
            <div>
                <label class="form-label mb-0" for="mobile_number">Mobile Number</label>
                <input type="text" class="form-control" id="mobile_number" placeholder="Recharge number" autocomplete="off">
            </div>
            <div>
                <label class="form-label mb-0" for="user_id">User ID</label>
                <input type="number" class="form-control" id="user_id" placeholder="User ID" autocomplete="off">
            </div>
            <div>
                <label class="form-label mb-0" for="transaction_id">Transaction ID</label>
                <input type="text" class="form-control" id="transaction_id" placeholder="Previous order / id" autocomplete="off">
            </div>
            <div>
                <label class="form-label mb-0" for="blocked_status">Blocked Status</label>
                <select class="form-select" id="blocked_status">
                    <option value="all">All</option>
                    <option value="blocked" selected>Blocked</option>
                    <option value="Success">Prev Success</option>
                    <option value="Pending">Prev Pending</option>
                    <option value="Processing">Prev Processing</option>
                </select>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-success" id="btnSubmit">Submit</button>
                <button type="button" class="btn btn-info" id="btnDownload">Export CSV</button>
            </div>
        </div>

        <div class="d-flex align-items-center gap-1 mb-3">
            <span class="text-muted small">Show</span>
            <select class="form-select form-select-sm" id="show" style="width:auto;">
                <option value="10">10</option>
                <option value="25" selected>25</option>
                <option value="50">50</option>
                <option value="100">100</option>
            </select>
            <span class="text-muted small">entries</span>
        </div>

        <div class="table-responsive">
            <table class="table table-bordered table-striped align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>Date &amp; Time</th>
                        <th>User ID</th>
                        <th>User Name</th>
                        <th>Mobile Number</th>
                        <th>Amount</th>
                        <th>Previous Txn ID</th>
                        <th>Previous Status</th>
                        <th>Block Reason</th>
                        <th>Remaining Wait</th>
                    </tr>
                </thead>
                <tbody id="dupBody">
                    <tr><td colspan="10" class="text-center text-muted py-4">No data available in table</td></tr>
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center mt-3">
            <div class="small text-muted" id="paginationInfo"></div>
            <div class="btn-group">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnPrev">Prev</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnNext">Next</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script>
(function () {
    var page = 1, pages = 1;
    function payload() {
        return {
            from_date: $('#from_date').val(),
            to_date: $('#to_date').val(),
            mobile_number: $('#mobile_number').val(),
            user_id: $('#user_id').val(),
            transaction_id: $('#transaction_id').val(),
            blocked_status: $('#blocked_status').val(),
            show: $('#show').val(),
            page: page,
            _token: '{{ csrf_token() }}'
        };
    }
    function loadList() {
        $.ajax({
            url: '{{ route('duplicateRechargeBlocksList') }}',
            method: 'post',
            data: payload(),
            success: function (res) {
                $('#dupBody').html(res.rows || '');
                $('#paginationInfo').html(res.pagination || '');
                page = Number(res.page || 1);
                pages = Number(res.pages || 1);
                if (res.summary) {
                    $('#sumTotal').text('Filtered : ' + (res.summary.total || 0));
                    $('#sumToday').text('Today : ' + (res.summary.today || 0));
                }
            },
            error: function () {
                $('#dupBody').html('<tr><td colspan="10" class="text-center text-danger py-4">Unable to load report.</td></tr>');
            }
        });
    }
    $('#btnSubmit').on('click', function () { page = 1; loadList(); });
    $('#show').on('change', function () { page = 1; loadList(); });
    $('#btnPrev').on('click', function () { if (page > 1) { page--; loadList(); } });
    $('#btnNext').on('click', function () { if (page < pages) { page++; loadList(); } });
    $('#btnDownload').on('click', function () {
        var form = $('<form>', { method: 'POST', action: '{{ route('duplicateRechargeBlocksDownload') }}' });
        var data = payload();
        $.each(data, function (k, v) {
            form.append($('<input>', { type: 'hidden', name: k, value: v }));
        });
        form.appendTo('body').submit().remove();
    });
    loadList();
})();
</script>
@endsection
