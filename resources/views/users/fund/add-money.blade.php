@extends('layouts.master')
@section('title') Add Money @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Fund @endslot
@slot('title') Add Money @endslot
@endcomponent

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Bank details</h4>
            </div>
            <div class="card-body">
                @forelse($banks as $bank)
                    <div class="border rounded p-3 mb-3">
                        <div class="fw-semibold">{{ $bank['bank_name'] }} — {{ $bank['bank_branch'] }}</div>
                        <div>A/c name: {{ $bank['account_name'] }}</div>
                        <div>A/c no: {{ $bank['account_number'] }}</div>
                        <div>IFSC: {{ $bank['ifsc_code'] }}</div>
                        <div>Type: {{ $bank['account_type'] }}</div>
                    </div>
                @empty
                    <div class="text-muted mb-0">Bank details are not added yet. Add them in Admin → System → Banks and keep status ON.</div>
                @endforelse
                <a href="{{ url('users/fund/fund-request') }}" class="btn btn-light">Fund Request</a>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Add Money Online</h4>
            </div>
            <div class="card-body">
                @if(!empty($youpiEnabled))
                    <form id="youpiPayForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="youpiAmount">Amount</label>
                            <input type="number" name="amount" id="youpiAmount" class="form-control" min="1" step="0.01" required placeholder="Enter amount">
                        </div>
                        <button type="submit" class="btn btn-primary" id="youpiPayBtn">Pay now</button>
                        <p class="text-muted mt-3 mb-0" id="youpiPayMsg">Wallet is credited only after the bank payment is confirmed.</p>
                    </form>
                @elseif(!$upiOn)
                    <div class="alert alert-warning mb-0">Payment gateway is off. Use Fund Request, or contact support.</div>
                @else
                    <form id="addMoneyPageForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label">Payment method</label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="gateway" id="gwUpi" value="upi" checked>
                                <label class="form-check-label" for="gwUpi">
                                    UPI — ₹{{ $company->payment_gateway_min }} to ₹{{ $company->payment_gateway_max }}
                                </label>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Amount</label>
                            <input type="number" name="amount" class="form-control" min="1" step="1" required placeholder="Enter amount">
                        </div>
                        <button type="submit" class="btn btn-primary" id="addMoneyPageBtn">Pay now</button>
                        <a href="{{ url('users/fund/fund-request') }}" class="btn btn-light">Fund Request</a>
                    </form>
                @endif
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Recent online payments</h4>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Amount</th>
                                <th>Method</th>
                                <th>Status</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($recent as $row)
                                <tr>
                                    <td>{{ $row->order_id }}</td>
                                    <td>₹{{ number_format((float) $row->amount, 2) }}</td>
                                    <td>{{ (int) $row->upi === 2 ? 'QR' : 'UPI' }}</td>
                                    <td>{{ $row->status }}</td>
                                    <td>{{ $row->created_at }}</td>
                                </tr>
                            @empty
                                @if(($youpiRecent ?? collect())->isEmpty())
                                <tr><td colspan="5" class="text-muted text-center">No online payments yet.</td></tr>
                                @endif
                            @endforelse
                            @foreach(($youpiRecent ?? collect()) as $row)
                                <tr>
                                    <td>{{ $row->order_id }}</td>
                                    <td>₹{{ number_format((float) $row->amount, 2) }}</td>
                                    <td>YouPI</td>
                                    <td>{{ $row->status }}</td>
                                    <td>{{ $row->created_at }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
@section('script')
<script>
$('#addMoneyPageForm').on('submit', function (e) {
    e.preventDefault();
    var url = '{{ route('addMoneyRequestSubmit') }}';
    var btn = $('#addMoneyPageBtn');
    btn.prop('disabled', true).text('Please wait...');
    $.ajax({
        url: url,
        method: 'POST',
        data: $(this).serialize(),
        dataType: 'json',
        success: function (data) {
            btn.prop('disabled', false).text('Pay now');
            if (data.type === 'success' && data.pay_url) {
                window.location.href = data.pay_url;
                return;
            }
            Error_Msg(data.type === 'error' ? 'Error' : 'Done', data.message || 'Unable to start payment.', data.type || 'error');
        },
        error: function () {
            btn.prop('disabled', false).text('Pay now');
            Error_Msg('Error', 'Unable to start payment.', 'error');
        }
    });
});
</script>
@if(!empty($youpiEnabled))
<script src="{{ rtrim(config('youpi.base_url'), '/') }}/youpi.js"></script>
<script src="{{ asset('assets/js/youpi-checkout.js') }}?v={{ user_build_serial() }}"></script>
<script>
(function () {
    var watching = false;
    function watchYoupi(data) {
        if (watching || !data || !data.paymentId) {
            return;
        }
        watching = true;
        var tries = 0;
        var timer = setInterval(function () {
            tries += 1;
            $.ajax({
                url: @json(route('youpiStatus')),
                method: 'POST',
                dataType: 'json',
                data: {
                    _token: @json(csrf_token()),
                    paymentId: data.paymentId
                },
                success: function (res) {
                    var status = (res && res.status) ? String(res.status) : '';
                    if (status === 'PAID') {
                        clearInterval(timer);
                        $('#youpiPayMsg').text('Payment confirmed. Wallet credited.');
                        window.location.reload();
                        return;
                    }
                    if (status === 'FAILED' || status === 'EXPIRED' || status === 'CANCELLED') {
                        clearInterval(timer);
                        watching = false;
                        $('#youpiPayBtn').prop('disabled', false).text('Pay now');
                        $('#youpiPayMsg').text('Payment was not completed.');
                    }
                }
            });
            if (tries >= 12) {
                clearInterval(timer);
                watching = false;
                $('#youpiPayBtn').prop('disabled', false).text('Pay now');
                $('#youpiPayMsg').text('Still waiting for bank confirmation. Refresh this page in a minute.');
            }
        }, 5000);
    }
    window.youpiOnCheckoutEvent = function (data) {
        $('#youpiPayMsg').text('Checking payment status...');
        watchYoupi(data);
    };
    window.youpiOnCheckoutClose = function (data) {
        $('#youpiPayMsg').text('Payment window closed. Waiting for bank confirmation.');
        watchYoupi(data);
    };
    $('#youpiPayForm').on('submit', function (e) {
        e.preventDefault();
        var btn = $('#youpiPayBtn');
        btn.prop('disabled', true).text('Please wait...');
        $('#youpiPayMsg').text('Starting payment...');
        $.ajax({
            url: @json(route('youpiPay')),
            method: 'POST',
            data: $(this).serialize(),
            dataType: 'json',
            success: function (data) {
                if (data && data.paymentId) {
                    $('#youpiPayMsg').text('Complete the UPI payment. The wallet is credited after confirmation.');
                    if (window.YoupiCheckout) {
                        window.YoupiCheckout.open(data);
                    } else if (data.checkoutUrl) {
                        window.location.href = data.checkoutUrl;
                    }
                    watchYoupi(data);
                    return;
                }
                btn.prop('disabled', false).text('Pay now');
                $('#youpiPayMsg').text((data && data.message) ? data.message : 'Unable to start payment.');
            },
            error: function (xhr) {
                btn.prop('disabled', false).text('Pay now');
                var message = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Unable to start payment.';
                $('#youpiPayMsg').text(message);
            }
        });
    });
})();
</script>
@endif
@endsection
