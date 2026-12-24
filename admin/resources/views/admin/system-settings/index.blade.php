@extends('layouts.master')
@section('title') {{ $pageTitle }} @endsection
@section('css')
<style>
    .ss-layout { display: grid; grid-template-columns: 250px 1fr; gap: 16px; align-items: start; }
    .ss-nav {
        background: #fff;
        border: 1px solid #e9ebec;
        border-radius: 10px;
        overflow: hidden;
    }
    .ss-nav h5 {
        margin: 0;
        padding: 14px 16px;
        background: #405189;
        color: #fff;
        font-size: .85rem;
        font-weight: 800;
        letter-spacing: .04em;
        text-transform: uppercase;
    }
    .ss-nav a {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 11px 14px;
        color: #495057;
        text-decoration: none;
        font-size: .84rem;
        font-weight: 600;
        border-bottom: 1px solid #f1f3f5;
    }
    .ss-nav a i { font-size: 1.05rem; color: #878a99; }
    .ss-nav a:hover { background: #f8f9fa; color: #405189; }
    .ss-nav a.active {
        background: #e8f8ee;
        color: #146c43;
    }
    .ss-nav a.active i { color: #22c55e; }
    .ss-card .card-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .ss-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 16px 20px;
    }
    .ss-field label {
        font-size: .78rem;
        font-weight: 700;
        color: #405189;
        margin-bottom: 6px;
        display: block;
    }
    .ss-input {
        display: flex;
        align-items: center;
        border: 1px solid #d5deea;
        border-radius: 8px;
        background: #fff;
        overflow: hidden;
    }
    .ss-input i {
        width: 38px;
        text-align: center;
        color: #405189;
        font-size: 1.05rem;
    }
    .ss-input .form-control {
        border: 0 !important;
        box-shadow: none !important;
        min-height: 40px;
    }
    .ss-switch {
        display: flex;
        align-items: center;
        justify-content: space-between;
        border: 1px solid #e9ebec;
        border-radius: 10px;
        padding: 12px 14px;
        background: #f8fafc;
        margin-top: 8px;
    }
    .ss-switch span { font-weight: 700; color: #405189; }
    @media (max-width: 992px) {
        .ss-layout { grid-template-columns: 1fr; }
        .ss-grid { grid-template-columns: 1fr; }
    }
</style>
@endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') System @endslot
@slot('title') System Setting @endslot
@endcomponent

<div class="ss-layout">
    <div class="ss-nav">
        <h5>System Setting</h5>
        <a href="{{ URL::asset('admin/system-settings/system') }}" class="{{ $page === 'system' ? 'active' : '' }}">
            <i class="ri-settings-3-line"></i> System setting
        </a>
        <a href="{{ URL::asset('admin/system-settings/service') }}" class="{{ $page === 'service' ? 'active' : '' }}">
            <i class="ri-settings-4-line"></i> Service setting
        </a>
        <a href="{{ URL::asset('admin/system-settings/account-activation') }}" class="{{ $page === 'account-activation' ? 'active' : '' }}">
            <i class="ri-money-rupee-circle-line"></i> Account activation charge
        </a>
        <a href="{{ URL::asset('admin/system-settings/add-money-charge') }}" class="{{ $page === 'add-money-charge' ? 'active' : '' }}">
            <i class="ri-settings-5-line"></i> Add money charge setting
        </a>
        <a href="{{ URL::asset('admin/system-settings/payment-gateway') }}" class="{{ $page === 'payment-gateway' ? 'active' : '' }}">
            <i class="ri-bank-card-line"></i> Payment gateway setting
        </a>
        <a href="{{ URL::asset('admin/system-settings/min-add-money') }}" class="{{ $page === 'min-add-money' ? 'active' : '' }}">
            <i class="ri-currency-line"></i> Minimum add money &amp; signup
        </a>
        <a href="{{ URL::asset('admin/system-settings/pusher') }}" class="{{ $page === 'pusher' ? 'active' : '' }}">
            <i class="ri-broadcast-line"></i> Pusher / FCM push
        </a>
    </div>

    <div class="card ss-card">
        <div class="card-header">
            <h4 class="card-title mb-0">{{ strtoupper($pageTitle) }}</h4>
            <button type="button" class="btn btn-success" id="ssSaveBtn">Save Setting</button>
        </div>
        <div class="card-body">
            <form id="ssForm">
                @csrf
                <input type="hidden" name="page" value="{{ $page }}">

                @if($page === 'system')
                    <div class="ss-grid">
                        @include('admin.system-settings._field', ['name' => 'fund_interval_minute', 'label' => 'Fund Interval(Minute)', 'icon' => 'ri-time-line', 'value' => $settings['fund_interval_minute'] ?? '15'])
                        @php
                            $intervalRechargeRaw = (int) ($settings['interval_recharge_minute'] ?? 30);
                            $intervalRechargeInRange = $intervalRechargeRaw >= 1 && $intervalRechargeRaw <= 30;
                        @endphp
                        <div class="ss-field">
                            <label for="interval_recharge_minute">Interval Recharge(Minute)</label>
                            <div class="ss-input">
                                <i class="ri-time-line"></i>
                                <select id="interval_recharge_minute" class="form-select" name="interval_recharge_minute" required>
                                    @unless($intervalRechargeInRange)
                                        <option value="" selected disabled>Current stored: {{ $intervalRechargeRaw }} (choose 1–30)</option>
                                    @endunless
                                    @for($m = 1; $m <= 30; $m++)
                                        <option value="{{ $m }}" {{ $intervalRechargeInRange && $intervalRechargeRaw === $m ? 'selected' : '' }}>{{ $m }}</option>
                                    @endfor
                                </select>
                            </div>
                            <div class="small text-muted mt-1">Whole minutes from 1 to 30. Applies to duplicate recharge checks without an app update. FAILED retries stay allowed.</div>
                        </div>
                        @include('admin.system-settings._field', ['name' => 'recharge_api_timeout', 'label' => 'Recharge API Timeout (Seconds)', 'icon' => 'ri-timer-flash-line', 'value' => $settings['recharge_api_timeout'] ?? '30'])
                        @include('admin.system-settings._field', ['name' => 'min_fund_transfer', 'label' => 'Minimum Fund Transfer', 'icon' => 'ri-money-rupee-circle-line', 'value' => $settings['min_fund_transfer'] ?? '500'])
                        @include('admin.system-settings._field', ['name' => 'max_fund_transfer', 'label' => 'Maximum Fund Transfer', 'icon' => 'ri-money-rupee-circle-line', 'value' => $settings['max_fund_transfer'] ?? '50000'])
                        @include('admin.system-settings._field', ['name' => 'balance_alert_below', 'label' => 'Balance Alert Below Then', 'icon' => 'ri-alarm-warning-line', 'value' => $settings['balance_alert_below'] ?? '500'])
                        @include('admin.system-settings._field', ['name' => 'referral_amount', 'label' => 'Referral Amount', 'icon' => 'ri-gift-line', 'value' => $settings['referral_amount'] ?? '0'])
                        @include('admin.system-settings._field', ['name' => 'wrong_login_attempt', 'label' => 'Wrong Login Attempt', 'icon' => 'ri-error-warning-line', 'value' => $settings['wrong_login_attempt'] ?? '3'])
                        @include('admin.system-settings._field', ['name' => 'max_payout_account', 'label' => 'Add maximum payout account', 'icon' => 'ri-bank-line', 'value' => $settings['max_payout_account'] ?? '20'])
                    </div>
                    <p class="text-muted mt-2 mb-0" style="font-size:.8rem">Recharge API Timeout: how long to wait for the recharge API (8–180 seconds). Use 45–60 if logs show “Operation timed out”; 180 only if the upstream API is very slow.</p>
                    <div class="row g-3 mt-2">
                        <div class="col-md-6">
                            <div class="ss-field">
                                <label for="admin_login_method">Admin login</label>
                                <select id="admin_login_method" class="form-select" name="admin_login_method">
                                    <option value="PASSWORD" {{ strtoupper($settings['admin_login_method'] ?? 'OTP') === 'PASSWORD' ? 'selected' : '' }}>Password</option>
                                    <option value="OTP" {{ strtoupper($settings['admin_login_method'] ?? 'OTP') !== 'PASSWORD' ? 'selected' : '' }}>OTP</option>
                                </select>
                                <small class="text-muted">Password = admin logs in after password. OTP = password then email/mobile OTP. Portal users still use each account’s Login Type.</small>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="ss-switch">
                                <span><i class="ri-close-circle-line text-danger me-1"></i> Stop All Transactions</span>
                                <div class="form-check form-switch mb-0">
                                    <input type="hidden" name="stop_all_transactions" value="0">
                                    <input class="form-check-input" type="checkbox" name="stop_all_transactions" value="1" {{ ($settings['stop_all_transactions'] ?? '0') == '1' ? 'checked' : '' }}>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="ss-switch">
                                <span><i class="ri-smartphone-line text-warning me-1"></i> App Without Login</span>
                                <div class="form-check form-switch mb-0">
                                    <input type="hidden" name="app_without_login" value="0">
                                    <input class="form-check-input" type="checkbox" name="app_without_login" value="1" {{ ($settings['app_without_login'] ?? '0') == '1' ? 'checked' : '' }}>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="ss-switch">
                                <span><i class="ri-notification-3-line text-primary me-1"></i> Send notification on Operator Down/UP</span>
                                <div class="form-check form-switch mb-0">
                                    <input type="hidden" name="operator_status_push" value="0">
                                    <input class="form-check-input" type="checkbox" name="operator_status_push" value="1" {{ ($settings['operator_status_push'] ?? '1') == '1' ? 'checked' : '' }}>
                                </div>
                            </div>
                        </div>
                    </div>
                @elseif($page === 'service')
                    <p class="text-muted mb-3">Turn services ON / OFF for users.</p>
                    <div class="row g-3">
                        @forelse($services as $svc)
                            <div class="col-md-6">
                                <div class="ss-switch">
                                    <span>{{ strtoupper($svc->service_name) }}</span>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" name="service_status[]" value="{{ $svc->id }}" {{ (int)$svc->status === 1 ? 'checked' : '' }}>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="col-12 text-muted">No services found.</div>
                        @endforelse
                    </div>
                @elseif($page === 'account-activation')
                    <div class="ss-grid">
                        @include('admin.system-settings._field', ['name' => 'activation_charge', 'label' => 'Account Activation Charge', 'icon' => 'ri-money-rupee-circle-line', 'value' => $settings['activation_charge']])
                    </div>
                    <div class="ss-switch mt-3">
                        <span>Enable activation charge</span>
                        <div class="form-check form-switch mb-0">
                            <input type="hidden" name="activation_charge_status" value="0">
                            <input class="form-check-input" type="checkbox" name="activation_charge_status" value="1" {{ $settings['activation_charge_status'] == '1' ? 'checked' : '' }}>
                        </div>
                    </div>
                @elseif($page === 'add-money-charge')
                    <div class="ss-grid">
                        <div class="ss-field">
                            <label for="add_money_charge_type">Charge Type</label>
                            <select id="add_money_charge_type" class="form-select" name="add_money_charge_type">
                                <option value="fixed" {{ $settings['add_money_charge_type'] === 'fixed' ? 'selected' : '' }}>Fixed</option>
                                <option value="percent" {{ $settings['add_money_charge_type'] === 'percent' ? 'selected' : '' }}>Percent</option>
                            </select>
                        </div>
                        @include('admin.system-settings._field', ['name' => 'add_money_charge_value', 'label' => 'Charge Value', 'icon' => 'ri-percent-line', 'value' => $settings['add_money_charge_value']])
                    </div>
                    <div class="ss-switch mt-3">
                        <span>Enable add money charge</span>
                        <div class="form-check form-switch mb-0">
                            <input type="hidden" name="add_money_charge_status" value="0">
                            <input class="form-check-input" type="checkbox" name="add_money_charge_status" value="1" {{ $settings['add_money_charge_status'] == '1' ? 'checked' : '' }}>
                        </div>
                    </div>
                @elseif($page === 'payment-gateway')
                    <div class="alert alert-primary">
                        When UPI is ON, the retailer pays this UPI ID. The wallet is not credited when the UPI app opens or when a UTR is typed.
                        After the amount is in your bank or UPI statement, open <strong>Fund → Pending Fund Requests</strong>, set Status to Approved, and submit.
                        That credits the retailer only. The admin wallet is not debited. Reject does not credit the wallet.
                    </div>
                    <div class="ss-grid">
                        <div class="ss-field">
                            <label for="payment_gateway">UPI payment</label>
                            <select id="payment_gateway" class="form-select" name="payment_gateway">
                                <option value="1" {{ (int)(optional($company)->payment_gateway ?? 0) === 1 ? 'selected' : '' }}>ON</option>
                                <option value="0" {{ (int)(optional($company)->payment_gateway ?? 0) !== 1 ? 'selected' : '' }}>OFF</option>
                            </select>
                        </div>
                        @include('admin.system-settings._field', ['name' => 'payment_gateway_key', 'label' => 'UPI ID', 'icon' => 'ri-bank-card-line', 'value' => optional($company)->payment_gateway_key ?? ''])
                        @include('admin.system-settings._field', ['name' => 'payment_gateway_min', 'label' => 'Minimum amount', 'icon' => 'ri-arrow-down-line', 'value' => optional($company)->payment_gateway_min ?? ''])
                        @include('admin.system-settings._field', ['name' => 'payment_gateway_max', 'label' => 'Maximum amount', 'icon' => 'ri-arrow-up-line', 'value' => optional($company)->payment_gateway_max ?? ''])
                    </div>
                @elseif($page === 'min-add-money')
                    <div class="ss-grid">
                        @include('admin.system-settings._field', ['name' => 'min_add_money', 'label' => 'Minimum Add Money', 'icon' => 'ri-money-rupee-circle-line', 'value' => $settings['min_add_money']])
                        @include('admin.system-settings._field', ['name' => 'min_signup_amount', 'label' => 'Minimum Signup Amount', 'icon' => 'ri-user-add-line', 'value' => $settings['min_signup_amount']])
                    </div>
                @elseif($page === 'pusher')
                    <div class="alert alert-info">
                        Pusher is optional (website live updates).
                        Android push uses Firebase <strong>HTTP v1</strong> with a service account JSON on the server — not Pusher keys, not a Legacy Server key.
                    </div>
                    <h5 class="mb-3">Website (Pusher) — optional</h5>
                    <div class="ss-grid">
                        @include('admin.system-settings._field', ['name' => 'pusher_app_id', 'label' => 'Pusher App ID', 'icon' => 'ri-fingerprint-line', 'value' => $settings['pusher_app_id']])
                        @include('admin.system-settings._field', ['name' => 'pusher_key', 'label' => 'Pusher Key', 'icon' => 'ri-key-2-line', 'value' => $settings['pusher_key']])
                        @include('admin.system-settings._field', ['name' => 'pusher_secret', 'label' => 'Pusher Secret', 'icon' => 'ri-lock-password-line', 'value' => $settings['pusher_secret']])
                        @include('admin.system-settings._field', ['name' => 'pusher_cluster', 'label' => 'Pusher Cluster', 'icon' => 'ri-global-line', 'value' => $settings['pusher_cluster']])
                    </div>
                    <h5 class="mt-4 mb-3">Android app push (Firebase FCM HTTP v1)</h5>
                    @php
                        $fcmStatus = \App\Services\FcmHttpV1Service::status();
                    @endphp
                    <div class="alert {{ !empty($fcmStatus['configured']) ? 'alert-success' : 'alert-danger' }}">
                        {{ $fcmStatus['message'] ?? '' }}
                        @if(!empty($fcmStatus['configured']))
                            <br><span class="small">Project: <code>{{ $fcmStatus['project_id'] ?? '' }}</code>. Credential file path is never shown here.</span>
                        @else
                            <br><span class="small">Set <code>FIREBASE_CREDENTIALS</code> in admin <code>.env</code> to a JSON file <strong>outside</strong> <code>public_html</code> / <code>public</code>. Do not paste keys into this form.</span>
                        @endif
                    </div>
                    <p class="text-muted" style="font-size:.82rem">
                        App channel: <code>high_importance_channel</code>.
                        Project must match the Android app: <code>netcellpay-fe31a</code>.
                        Legacy FCM Server Key is not used.
                    </p>
                @endif
            </form>
        </div>
    </div>
</div>
@endsection

@section('script')
<script>
$('#ssSaveBtn').on('click', function () {
    var btn = $(this);
    var page = $('input[name="page"]', '#ssForm').val();
    if (page === 'system') {
        var raw = String($('#interval_recharge_minute').val() || '').trim();
        var interval = parseInt(raw, 10);
        if (!/^\d+$/.test(raw) || !interval || interval < 1 || interval > 30) {
            Swal.fire({
                title: 'Error',
                text: 'Interval Recharge must be a whole number from 1 to 30 minutes.',
                icon: 'error'
            });
            return;
        }
    }
    btn.prop('disabled', true).text('Saving...');
    $.ajax({
        url: '{{ route('systemSettingSave') }}',
        method: 'post',
        dataType: 'json',
        data: $('#ssForm').serialize(),
        success: function (data) {
            btn.prop('disabled', false).text('Save Setting');
            Swal.fire({ title: data.type === 'success' ? 'Success' : 'Error', text: data.message, icon: data.type === 'success' ? 'success' : 'error' });
        },
        error: function (xhr) {
            btn.prop('disabled', false).text('Save Setting');
            var message = 'Unable to save setting';
            if (xhr.responseJSON && xhr.responseJSON.message) {
                message = xhr.responseJSON.message;
            } else if (xhr.status === 419) {
                message = 'Session expired. Please refresh the page and try again.';
            }
            Swal.fire({ title: 'Error', text: message, icon: 'error' });
        }
    });
});
</script>
@endsection
