@extends('layouts.master')
@section('title') User Transaction @endsection

@section('css')
<style>
.ut-stat{display:inline-flex;align-items:center;gap:.35rem;padding:8px 14px;border-radius:999px;font-weight:600;border:2px solid;margin:0 8px 8px 0;background:#fff;font-size:.85rem}
.ut-wallet{color:#0f766e;border-color:#0f766e}
.ut-credit{color:#15803d;border-color:#15803d}
.ut-debit{color:#b91c1c;border-color:#b91c1c}
.ut-count{color:#1d4ed8;border-color:#1d4ed8}
.ut-profile{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px}
.ut-profile b{color:#0f172a}
.ut-status{display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.75rem;font-weight:700}
.ut-ok{background:#dcfce7;color:#166534}
.ut-bad{background:#fee2e2;color:#991b1b}
.ut-wait{background:#fef3c7;color:#92400e}
.ut-refund{background:#dbeafe;color:#1d4ed8}
</style>
@endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') Users @endslot
@slot('title') User Transaction @endslot
@endcomponent

<div class="card">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="user_mobile">User Number</label>
                <input id="user_mobile" type="tel" class="form-control" maxlength="10" inputmode="numeric" placeholder="Enter 10-digit user mobile" autocomplete="tel">
            </div>
            <div class="col-md-auto">
                <button type="button" class="btn btn-success" id="userTxnSearch">
                    <i class="ri-search-line me-1"></i> Show
                </button>
            </div>
        </div>
        <div class="text-muted small mt-2">Details open as soon as the 10-digit number is entered.</div>
        <div id="userTxnMessage" class="mt-3"></div>
        <div id="userTxnProfile" class="ut-profile mt-3" style="display:none;"></div>
        <div id="userTxnSummary" class="mt-3"></div>
        <div class="table-responsive mt-3">
            <table class="table table-bordered table-sm align-middle" id="userTxnTable" style="display:none;">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Order</th>
                        <th>Type</th>
                        <th>Dr/Cr</th>
                        <th>Number</th>
                        <th>Operator</th>
                        <th class="text-end">Amount</th>
                        <th class="text-end">Total</th>
                        <th class="text-end">Commission</th>
                        <th class="text-end">Opening</th>
                        <th class="text-end">Closing</th>
                        <th>Status</th>
                        <th>Refund</th>
                        <th>Remark</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@section('script')
<script>
(function () {
    var timer = null;
    var lastMobile = '';

    function esc(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function statusHtml(status) {
        var text = String(status || '-');
        var key = text.toLowerCase();
        var cls = 'ut-wait';
        if (key === 'success' || key === 'active') cls = 'ut-ok';
        if (key === 'refunded' || key === 'reversed') cls = 'ut-refund';
        if (key === 'failed' || key === 'failure' || key === 'deactive') cls = 'ut-bad';
        return '<span class="ut-status ' + cls + '">' + esc(text) + '</span>';
    }

    function refundHtml(row) {
        if (!row.refund_text) {
            return '-';
        }
        if (row.can_refund) {
            return '<div class="text-danger fw-semibold">' + esc(row.refund_text) + '</div>' +
                '<button type="button" class="btn btn-sm btn-success mt-1 js-refund-wallet" data-id="' + esc(row.id) + '">Return to wallet</button>' +
                '<div class="small mt-1 js-refund-note"></div>';
        }
        return '<span class="ut-status ut-ok">' + esc(row.refund_text) + '</span>';
    }

    function clearResult() {
        $('#userTxnProfile').hide().empty();
        $('#userTxnSummary').empty();
        $('#userTxnTable').hide().find('tbody').empty();
    }

    function lookup() {
        var mobile = $('#user_mobile').val().replace(/\D+/g, '').slice(0, 10);
        $('#user_mobile').val(mobile);
        if (mobile.length !== 10) {
            lastMobile = '';
            clearResult();
            $('#userTxnMessage').html(mobile.length ? '<div class="text-muted">Enter all 10 digits.</div>' : '');
            return;
        }
        if (mobile === lastMobile) {
            return;
        }
        lastMobile = mobile;
        $('#userTxnMessage').html('<div class="text-muted">Loading...</div>');
        $.ajax({
            url: '{{ route('userTransactionsLookup') }}',
            method: 'POST',
            dataType: 'json',
            data: { mobile: mobile, _token: '{{ csrf_token() }}' },
            success: function (res) {
                if (!res || res.type !== 'success') {
                    clearResult();
                    $('#userTxnMessage').html('<div class="text-danger">' + esc((res && res.message) || 'User not found.') + '</div>');
                    return;
                }
                var user = res.user || {};
                var summary = res.summary || {};
                $('#userTxnMessage').empty();
                $('#userTxnProfile').html(
                    '<div class="row g-2">' +
                    '<div class="col-md-4"><b>' + esc(user.name) + '</b><div>' + esc(user.mobile) + '</div></div>' +
                    '<div class="col-md-2"><div class="text-muted small">Role</div><b>' + esc(user.role) + '</b></div>' +
                    '<div class="col-md-3"><div class="text-muted small">Parent</div><b>' + esc(user.parent) + '</b></div>' +
                    '<div class="col-md-3"><div class="text-muted small">Scheme</div><b>' + esc(user.scheme) + '</b></div>' +
                    '<div class="col-md-2"><div class="text-muted small">Status</div>' + statusHtml(user.status) + '</div>' +
                    '<div class="col-md-2"><div class="text-muted small">Joined</div><b>' + esc(user.joined) + '</b></div>' +
                    '</div>'
                ).show();
                $('#userTxnSummary').html(
                    '<span class="ut-stat ut-wallet">Wallet ₹' + esc(user.wallet) + '</span>' +
                    '<span class="ut-stat ut-credit">Credit ₹' + esc(summary.credit) + '</span>' +
                    '<span class="ut-stat ut-debit">Debit ₹' + esc(summary.debit) + '</span>' +
                    '<span class="ut-stat ut-count">Transactions ' + esc(summary.count) + '</span>' +
                    '<div class="text-muted small mt-1">Showing latest ' + esc(summary.shown) + ' of ' + esc(summary.count) + '.</div>'
                );
                var html = '';
                (res.data || []).forEach(function (row) {
                    html += '<tr>' +
                        '<td>' + esc(row.date) + '</td>' +
                        '<td>' + esc(row.order_id) + '</td>' +
                        '<td>' + esc(row.type) + '</td>' +
                        '<td>' + esc(row.fund_type) + '</td>' +
                        '<td>' + esc(row.number) + '</td>' +
                        '<td>' + esc(row.operator) + '</td>' +
                        '<td class="text-end">' + esc(row.amount) + '</td>' +
                        '<td class="text-end">' + esc(row.total_amount) + '</td>' +
                        '<td class="text-end">' + esc(row.commission) + '</td>' +
                        '<td class="text-end">' + esc(row.opening) + '</td>' +
                        '<td class="text-end">' + esc(row.closing) + '</td>' +
                        '<td>' + statusHtml(row.status) + '</td>' +
                        '<td>' + refundHtml(row) + '</td>' +
                        '<td>' + esc(row.remark) + '</td>' +
                        '</tr>';
                });
                if (!html) {
                    html = '<tr><td colspan="14" class="text-center text-muted">No transactions found.</td></tr>';
                }
                $('#userTxnTable').show().find('tbody').html(html);
            },
            error: function () {
                clearResult();
                $('#userTxnMessage').html('<div class="text-danger">Could not load user details.</div>');
            }
        });
    }

    $('#user_mobile').on('input', function () {
        this.value = this.value.replace(/\D+/g, '').slice(0, 10);
        clearTimeout(timer);
        timer = setTimeout(lookup, 250);
    });
    $('#userTxnSearch').on('click', function () {
        lastMobile = '';
        lookup();
    });
    $(document).on('click', '.js-refund-wallet', function (e) {
        e.preventDefault();
        var button = $(this);
        var id = button.attr('data-id');
        var note = button.closest('td').find('.js-refund-note');
        if (!id) {
            note.html('<span class="text-danger">This row has no transaction id.</span>');
            return;
        }
        button.prop('disabled', true).text('Please wait...');
        note.html('<span class="text-muted">Returning to wallet...</span>');
        $.ajax({
            url: '{{ route('userTransactionsRefund') }}',
            method: 'POST',
            dataType: 'json',
            data: { report_id: id, _token: '{{ csrf_token() }}' },
            success: function (res) {
                if (!res || res.type !== 'success') {
                    button.prop('disabled', false).text('Return to wallet');
                    note.html('<span class="text-danger">' + esc((res && res.message) || 'Refund failed.') + '</span>');
                    return;
                }
                note.html('<span class="text-success">' + esc(res.message) + '</span>');
                $('#userTxnMessage').html('<div class="text-success">' + esc(res.message) + '</div>');
                lastMobile = '';
                lookup();
            },
            error: function (xhr) {
                var message = (xhr.responseJSON && xhr.responseJSON.message) || 'Could not return the amount.';
                button.prop('disabled', false).text('Return to wallet');
                note.html('<span class="text-danger">' + esc(message) + '</span>');
                $('#userTxnMessage').html('<div class="text-danger">' + esc(message) + '</div>');
            }
        });
    });
    $('#user_mobile').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            lastMobile = '';
            lookup();
        }
    });
})();
</script>
@endsection
