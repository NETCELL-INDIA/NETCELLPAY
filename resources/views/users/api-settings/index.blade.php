@extends('layouts.master')
@section('title')
API Settings
@endsection

@section('content')
@php
    $apiKey = $user->api_key ?: 'YOUR_API_KEY';
    $balanceSample = $baseUrl . '/Balance?api_key=' . urlencode($apiKey);
    $rechargeSample = $baseUrl . '/Recharge?api_key=' . urlencode($apiKey) . '&number=9876543210&amount=199&provider_id=1&service_id=1&request_order_id=REQ' . date('YmdHis');
    $statusSample = $baseUrl . '/RechargeStatus?api_key=' . urlencode($apiKey) . '&request_order_id=REQ' . date('YmdHis');
    $complaintSample = $baseUrl . '/RechargeComplaint?api_key=' . urlencode($apiKey) . '&order_id=RC20260817111918870042258&subject=Wrong%20recharge';
    $billFetchSample = $baseUrl . '/BillFetch?api_key=' . urlencode($apiKey) . '&provider_id=10&service_id=5&number=1234567890';
    $billPaySample = $baseUrl . '/BillPay?api_key=' . urlencode($apiKey) . '&number=1234567890&amount=500&provider_id=10&service_id=5&request_order_id=BILL' . date('YmdHis');
    $billStatusSample = $baseUrl . '/BillStatus?api_key=' . urlencode($apiKey) . '&request_order_id=BILL' . date('YmdHis');
    $savedIp = trim((string) ($user->ip_address ?? ''));
    $ipOpen = ($savedIp === '' || in_array($savedIp, ['0.0.0.0', '1.1.1.1'], true));
@endphp
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">API Management</h4>
                <p class="text-muted mb-0">GET query-string APIs. PIN is not required. Send a unique <code>request_order_id</code> for every recharge.</p>
            </div>
            <div class="card-body">
                @php $st = $apiStatus ?? ['key' => false, 'secret' => false, 'enabled' => true, 'mode' => 'production', 'ip_ready' => false, 'callback' => false, 'last' => null]; @endphp
                <div class="row g-2 mb-3">
                    <div class="col-md-4"><div class="border rounded p-2"><small class="text-muted">API key</small><div class="fw-semibold">{{ $st['key'] ? 'Generated' : 'Missing' }}</div></div></div>
                    <div class="col-md-4"><div class="border rounded p-2"><small class="text-muted">API secret</small><div class="fw-semibold">{{ $st['secret'] ? 'Required on every call' : 'Not set' }}</div></div></div>
                    <div class="col-md-4"><div class="border rounded p-2"><small class="text-muted">API access</small><div class="fw-semibold">{{ $st['enabled'] ? 'Enabled' : 'Disabled' }}</div></div></div>
                    <div class="col-md-4"><div class="border rounded p-2"><small class="text-muted">Mode</small><div class="fw-semibold">{{ $st['mode'] === 'sandbox' ? 'Test API (Sandbox)' : 'Production API' }}</div></div></div>
                    <div class="col-md-4"><div class="border rounded p-2"><small class="text-muted">IP whitelist</small><div class="fw-semibold">{{ $st['ip_ready'] ? 'Saved' : 'Not approved' }}</div></div></div>
                    <div class="col-md-4"><div class="border rounded p-2"><small class="text-muted">Callback URL</small><div class="fw-semibold">{{ $st['callback'] ? 'Saved' : 'Missing' }}</div></div></div>
                </div>
                <p class="mb-3 text-muted">Last API request: {{ !empty($st['last']) ? ($st['last']->created_at.' · '.$st['last']->endpoint.' · '.$st['last']->result) : 'None yet' }}</p>
                @if(session('success'))
                    <div class="alert alert-success">{{ session('success') }}</div>
                @endif
                @if(session('error'))
                    <div class="alert alert-danger">{{ session('error') }}</div>
                @endif

                <form action="{{ url('users/api-settings/save') }}" method="POST">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label">API Key</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="api_key" value="{{ $user->api_key }}" readonly>
                                <button type="button" class="btn btn-outline-success" id="generate_api_key_btn">{{ $user->api_key ? 'Regenerate API Key' : 'Generate API Key' }}</button>
                            </div>
                            <small class="text-muted">Keep this secret. Regenerating a key disables the old one immediately.</small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">API Secret</label>
                            <div id="api_secret_once" class="alert alert-warning d-none"></div>
                            <div class="d-flex gap-2 flex-wrap">
                                <button type="button" class="btn btn-outline-success" id="generate_api_secret_btn">{{ ($user->api_secret_hash ?? '') !== '' ? 'Regenerate API Secret' : 'Generate API Secret' }}</button>
                                @if(($user->api_secret_hash ?? '') !== '')
                                    <button type="button" class="btn btn-outline-danger" id="clear_api_secret_btn">Clear API Secret</button>
                                @endif
                            </div>
                            <small class="text-muted d-block mt-1">Until you generate a secret, the API key alone is enough. After a secret is set, every call must also send <code>api_secret</code>. The secret is stored as a hash and is shown only once.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Enable / Disable API</label>
                            <select name="api_enabled" class="form-select">
                                <option value="1" {{ (int) ($user->api_enabled ?? 1) === 1 ? 'selected' : '' }}>Enabled</option>
                                <option value="0" {{ (int) ($user->api_enabled ?? 1) === 0 ? 'selected' : '' }}>Disabled</option>
                            </select>
                            <small class="text-muted">Disabled blocks API calls only. Website login stays open.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Production / Sandbox</label>
                            <select name="api_mode" class="form-select">
                                <option value="production" {{ ($user->api_mode ?? 'production') !== 'sandbox' ? 'selected' : '' }}>Production API</option>
                                <option value="sandbox" {{ ($user->api_mode ?? 'production') === 'sandbox' ? 'selected' : '' }}>Test API (Sandbox)</option>
                            </select>
                            <small class="text-muted">Sandbox uses the same URL but does not debit the wallet and does not send a recharge. Production is the live API.</small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Recharge Callback URL</label>
                            <input type="text" name="callback_url" class="form-control" value="{{ old('callback_url', $user->callback_url) }}" placeholder="https://your-site.com/recharge-callback">
                            <small class="text-muted">We call this as GET: <code>?request_order_id=&amp;status=&amp;amount=&amp;order_id=&amp;operator_id=&amp;balance=</code>. Those parameters stay the same.</small>
                        </div>
                        <div class="col-md-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="callback_send_pending" value="1" id="callback_send_pending" {{ (int) ($user->callback_send_pending ?? 0) === 1 ? 'checked' : '' }}>
                                <label class="form-check-label" for="callback_send_pending">Send Pending callback</label>
                            </div>
                            <small class="text-muted d-block">Off by default. Success and Failed are already sent. Refund is sent when the wallet is credited, and the URL status stays Success. Pending is sent once and does not block the later Success or Failed callback.</small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Webhook Secret</label>
                            <div id="webhook_secret_once" class="alert alert-warning d-none"></div>
                            <div class="d-flex gap-2 flex-wrap">
                                <button type="button" class="btn btn-outline-success" id="generate_webhook_secret_btn">{{ ($user->webhook_secret ?? '') !== '' ? 'Regenerate Webhook Secret' : 'Generate Webhook Secret' }}</button>
                                @if(($user->webhook_secret ?? '') !== '')
                                    <button type="button" class="btn btn-outline-danger" id="clear_webhook_secret_btn">Clear Webhook Secret</button>
                                @endif
                                <button type="button" class="btn btn-outline-primary" id="test_webhook_btn">Test Webhook</button>
                            </div>
                            <small class="text-muted d-block mt-1">Until you generate a secret, callbacks have no secret header. After it is set, we send <code>X-Webhook-Secret</code>. It is not added to the URL. The test uses order id TEST-WEBHOOK and does not debit the wallet.</small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Complaint Callback URL</label>
                            <input type="text" name="complaint_callback_url" class="form-control" value="{{ old('complaint_callback_url', $user->complaint_callback_url) }}" placeholder="https://your-site.com/complaint-callback">
                            <small class="text-muted">We call this as GET: <code>?status=&amp;decision_remark=&amp;request_id=&amp;decision_date=</code></small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">IP Whitelist</label>
                            @if($ipOpen)
                                <div class="alert alert-warning py-2">API calls are blocked until you save a server IP. Blank, <code>0.0.0.0</code> and <code>1.1.1.1</code> are not allowed.</div>
                            @endif
                            <input type="text" name="ip_address" class="form-control" value="{{ old('ip_address', $user->ip_address) }}" placeholder="203.0.113.10, 203.0.113.11">
                            <small class="text-muted d-block mt-1">Browser IP right now: <strong>{{ $clientIp }}</strong>. The API checks the server that calls us, which may be a different IP.</small>
                            <small class="text-muted d-block">Blank is blocked. Enter one IP, or several separated by commas. Use <code>*</code> only if every IP should be allowed.</small>
                            @if(($rejectedIps ?? collect())->count())
                                <div class="table-responsive mt-2">
                                    <table class="table table-sm table-bordered mb-0">
                                        <thead>
                                            <tr>
                                                <th>Rejected IP</th>
                                                <th>Reason</th>
                                                <th>Time</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($rejectedIps as $ipRow)
                                            <tr>
                                                <td><strong>{{ $ipRow->ip_address }}</strong></td>
                                                <td>{{ $ipRow->reason }}</td>
                                                <td>{{ $ipRow->created_at ? \Carbon\Carbon::parse($ipRow->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                            </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <small class="text-muted">Copy the rejected server IP into the box above and save. The same IP is logged at most once every 15 minutes.</small>
                            @endif
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary">Save API Settings</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Callback log</h4>
                <p class="text-muted mb-0">Last 25 API recharges and bill pays. This list does not move wallet money.</p>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Your ID</th>
                                <th>Our order</th>
                                <th>Number</th>
                                <th>Amount</th>
                                <th>Status</th>
                                <th>Callback</th>
                                <th>Response</th>
                                <th>Retry</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($callbackLogs as $log)
                                @php
                                    $sent = (int) ($log->callback_status ?? 0) === 1;
                                    $callbackUrl = trim((string) ($log->api_partner_call_back_url ?? ''));
                                    $callbackResponse = trim(strip_tags((string) ($log->api_partner_callback_response ?? '')));
                                    if (strlen($callbackResponse) > 80) {
                                        $callbackResponse = substr($callbackResponse, 0, 80) . '...';
                                    }
                                @endphp
                                <tr>
                                    <td>{{ $log->created_at ? \Carbon\Carbon::parse($log->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                    <td>{{ $log->request_order_id ?: '-' }}</td>
                                    <td>{{ $log->order_id ?: '-' }}</td>
                                    <td>{{ $log->number ?: '-' }}</td>
                                    <td>{{ $log->total_amount ?: '-' }}</td>
                                    <td>{{ $log->status ?: '-' }}</td>
                                    <td>
                                        @if($sent && $callbackUrl !== '')
                                            Sent
                                        @elseif($sent)
                                            Not delivered
                                        @else
                                            Waiting
                                        @endif
                                    </td>
                                    <td>{{ $callbackResponse !== '' ? $callbackResponse : '-' }}</td>
                                    <td>
                                        @if(! $sent)
                                            <button type="button" class="btn btn-sm btn-outline-warning btn-retry-callback" data-id="{{ $log->id }}">Retry</button>
                                        @else
                                            -
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="text-center text-muted">No API transactions yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Callback Delivery History</h4>
                <p class="text-muted mb-0">Last 30 attempts. The webhook secret is not stored here.</p>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Order</th>
                                <th>Event</th>
                                <th>HTTP</th>
                                <th>Result</th>
                                <th>Message</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($callbackDeliveries ?? []) as $row)
                                <tr>
                                    <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                    <td>{{ $row->order_id ?: '-' }}</td>
                                    <td>{{ $row->event }}</td>
                                    <td>{{ (int) $row->http_code }}</td>
                                    <td>{{ (int) $row->delivered === 1 ? 'Delivered' : 'Failed' }}</td>
                                    <td>{{ $row->message ?: '-' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted">No callback attempts yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Complaint callback log</h4>
                <p class="text-muted mb-0">Last 25 API complaints. Sent means your complaint callback URL returned success. This list does not move wallet money.</p>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Request ID</th>
                                <th>Order</th>
                                <th>Subject</th>
                                <th>Status</th>
                                <th>Callback</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($complaintLogs ?? []) as $log)
                                <tr>
                                    <td>{{ $log->created_at ? \Carbon\Carbon::parse($log->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                    <td>{{ $log->request_id ?: '-' }}</td>
                                    <td>{{ $log->order_id ?: '-' }}</td>
                                    <td>{{ $log->subject ?: '-' }}</td>
                                    <td>{{ $log->status ?: '-' }}</td>
                                    <td>{{ (int) ($log->callback_status ?? 0) === 1 ? 'Sent' : 'Waiting' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted">No API complaints yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">API Request Logs</h4>
                <p class="text-muted mb-0">Last 50 calls. The API key and secret are not stored in this log.</p>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Endpoint</th>
                                <th>IP</th>
                                <th>Result</th>
                                <th>Message</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($requestLogs ?? []) as $log)
                                <tr>
                                    <td>{{ $log->created_at ? \Carbon\Carbon::parse($log->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                                    <td>{{ $log->endpoint }}</td>
                                    <td>{{ $log->ip_address }}</td>
                                    <td>{{ $log->result }}</td>
                                    <td>{{ $log->message }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted">No API requests yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">API Documentation</h4>
            </div>
            <div class="card-body">
                <p class="mb-3"><strong>Base URL:</strong> <code>{{ $baseUrl }}</code> &nbsp; <strong>Method:</strong> GET</p>
                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle">
                        <thead>
                            <tr>
                                <th>API</th>
                                <th>URL</th>
                                <th>Required parameters</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Balance</td>
                                <td><code>{{ $baseUrl }}/Balance</code></td>
                                <td><code>api_key</code></td>
                            </tr>
                            <tr>
                                <td>Recharge</td>
                                <td><code>{{ $baseUrl }}/Recharge</code></td>
                                <td>
                                    <code>api_key</code>, <code>number</code>, <code>amount</code>, <code>provider_id</code>, <code>service_id</code>, <code>request_order_id</code><br>
                                    Optional: <code>state_id</code>. If it is omitted, the circle is taken from the mobile number.
                                </td>
                            </tr>
                            <tr>
                                <td>Recharge Status</td>
                                <td><code>{{ $baseUrl }}/RechargeStatus</code></td>
                                <td><code>api_key</code>, <code>request_order_id</code> (your ID, not our <code>order_id</code>)</td>
                            </tr>
                            <tr>
                                <td>Recharge Complaint</td>
                                <td><code>{{ $baseUrl }}/RechargeComplaint</code></td>
                                <td><code>api_key</code>, <code>order_id</code> (our RC… ID), <code>subject</code></td>
                            </tr>
                            <tr>
                                <td>Bill Fetch</td>
                                <td><code>{{ $baseUrl }}/BillFetch</code></td>
                                <td>
                                    <code>api_key</code>, <code>provider_id</code>, <code>service_id</code>, <code>number</code> (customer account)<br>
                                    Optional extra biller fields: <code>filed_2</code>, <code>filed_3</code>
                                </td>
                            </tr>
                            <tr>
                                <td>Bill Pay</td>
                                <td><code>{{ $baseUrl }}/BillPay</code></td>
                                <td>
                                    <code>api_key</code>, <code>number</code>, <code>amount</code>, <code>provider_id</code>, <code>service_id</code>, <code>request_order_id</code><br>
                                    Same wallet rules as recharge. Send a new <code>request_order_id</code> every time.
                                </td>
                            </tr>
                            <tr>
                                <td>Bill Status</td>
                                <td><code>{{ $baseUrl }}/BillStatus</code></td>
                                <td><code>api_key</code>, <code>request_order_id</code> (your ID from Bill Pay, not our <code>order_id</code>)</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <h5 class="mb-2">Sample requests</h5>
                <p class="mb-1"><strong>Balance</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $balanceSample }}</pre>
                <p class="mb-1"><strong>Recharge</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $rechargeSample }}</pre>
                <p class="mb-1"><strong>Status</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $statusSample }}</pre>
                <p class="mb-1"><strong>Complaint</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $complaintSample }}</pre>
                <p class="mb-1"><strong>Bill Fetch</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $billFetchSample }}</pre>
                <p class="mb-1"><strong>Bill Pay</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $billPaySample }}</pre>
                <p class="mb-1"><strong>Bill Status</strong></p>
                <pre class="bg-light p-2 small mb-3" style="white-space:pre-wrap;">{{ $billStatusSample }}</pre>

                <h5 class="mb-2">Balance response</h5>
                <pre class="bg-light p-2 small mb-3">{
  "type": "success",
  "message": "Get sucessfuly",
  "balance": 1250.50
}</pre>

                <h5 class="mb-2">Recharge response</h5>
                <pre class="bg-light p-2 small mb-3">{
  "number": "9876543210",
  "status": "Success | Pending | Failed",
  "amount": 199,
  "order_id": "RC20260817111918870042258",
  "request_order_id": "REQ20260817111918",
  "operator_id": "OP123",
  "type": "success",
  "remark": "...",
  "message": "...",
  "commission": 0,
  "balance": 1250.50
}</pre>
                <p class="text-muted">If <code>type</code> is <code>error</code>, check <code>message</code> (invalid API key, duplicate <code>request_order_id</code>, IP not allowed, wallet, operator, etc.).</p>

                <h5 class="mb-2">Status / receipt response</h5>
                <pre class="bg-light p-2 small mb-3">{
  "type": "success",
  "message": "Get sucessfuly",
  "provider_name": "Airtel",
  "balance": 1250.50,
  "data": {
    "order_id": "RC...",
    "request_order_id": "REQ...",
    "status": "Success",
    "number": "9876543210",
    "amount": "199.00",
    "operator_id": "OP123"
  }
}</pre>

                <h5 class="mb-2">Notes</h5>
                <ul class="mb-0">
                    <li>Do not send <code>pin</code>.</li>
                    <li>Balance URL, Recharge, and Recharge Status all return current wallet as <code>balance</code>.</li>
                    <li><code>request_order_id</code> = your unique txn id. Reuse returns “request order id already exists.”</li>
                    <li><code>order_id</code> = our system id (starts with RC…). Use this for complaints.</li>
                    <li><code>service_id</code>: 1 = Mobile, 2 = DTH, 4 = Postpaid. Other bill operators use the <code>service_id</code> in the bill table below.</li>
                    <li>Bill Fetch does not debit the wallet. Bill Pay does. Bill Status uses your <code>request_order_id</code>.</li>
                    <li>Use <code>provider_id</code> from the operator tables below. Sample bill IDs in the URLs above are examples only.</li>
                    <li>Add <code>api_secret</code> only after you generate one. Leave it out until then.</li>
                    <li>Production API debits the wallet. Sandbox returns <code>"mode":"sandbox"</code> and does not debit.</li>
                    <li>Disabled API returns <code>API is disabled</code>.</li>
                    <li>Success, Failed and Refund callbacks use the same URL parameters. Refund keeps <code>status=Success</code>. The header <code>X-Webhook-Event</code> says success, failed, refund or pending.</li>
                    <li>Pending callback is off until you tick it and save. Webhook secret is optional and is only the <code>X-Webhook-Secret</code> header.</li>
                </ul>
                <h5 class="mt-4 mb-2">Developer Tools</h5>
                @php
                    $devVersion = \App\Services\ApiPartnerDocs::version();
                    $devErrors = \App\Services\ApiPartnerDocs::errors();
                    $devSamples = \App\Services\ApiPartnerDocs::samples();
                    $devCodes = \App\Services\ApiPartnerDocs::codes($baseUrl);
                @endphp
                <p class="mb-2"><strong>API Version:</strong> {{ $devVersion['name'] }}. Path <code>{{ $devVersion['path'] }}</code>. {{ $devVersion['note'] }}</p>
                <a class="btn btn-outline-success" href="{{ route('apiSettingsPostman') }}">Download Postman Collection</a>
                <p class="text-muted mt-2">The collection has an empty <code>api_key</code>. Paste your key in Postman. The file does not contain your live key or secret.</p>

                <h6 class="mt-3">Sample JSON request</h6>
                <p class="text-muted mb-1">Send these fields as the GET query. Do not POST this JSON body.</p>
                <pre class="bg-light p-2 small">{{ json_encode($devSamples['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                <h6>Sample JSON response</h6>
                <pre class="bg-light p-2 small">{{ json_encode($devSamples['recharge'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                <h6>Sample error</h6>
                <pre class="bg-light p-2 small">{{ json_encode($devSamples['error'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                <p class="text-muted">Production JSON has no <code>mode</code> field. Sandbox adds <code>"mode":"sandbox"</code> and does not debit the wallet.</p>

                <h6 class="mt-3">Error reference</h6>
                <p class="text-muted">There is no numeric error code. Read <code>type</code> and <code>message</code>. The spellings below are the live strings.</p>
                <div class="table-responsive mb-3">
                    <table class="table table-bordered table-sm">
                        <thead><tr><th>Message</th><th>When</th></tr></thead>
                        <tbody>
                            @foreach($devErrors as $err)
                                <tr><td><code>{{ $err['message'] }}</code></td><td>{{ $err['when'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @foreach($devCodes as $language => $code)
                    <h6 class="mt-3">{{ $language }}</h6>
                    <pre class="bg-light p-2 small mb-2" style="white-space:pre-wrap;">{{ $code }}</pre>
                @endforeach
                <p class="text-muted">Android guide: use OkHttp or HttpURLConnection with GET. Add <code>api_secret</code> only after you generate one. Use a new <code>request_order_id</code> every time. This is not the retailer app login API.</p>

                <button type="button" class="btn btn-outline-primary mt-3" id="sandbox_test_btn">Test API (Sandbox sample)</button>
                <pre id="sandbox_result" class="bg-light p-2 small mt-2 mb-0 d-none" style="white-space:pre-wrap;"></pre>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Operator IDs (<code>provider_id</code>)</h4>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>provider_id</th>
                                <th>Operator</th>
                                <th>service_id</th>
                                <th>Service</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($providers as $p)
                            <tr>
                                <td>{{ $p->id }}</td>
                                <td>{{ $p->provider_name }}</td>
                                <td>{{ $p->service_id }}</td>
                                <td>{{ $p->service_name }}</td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="4" class="text-center text-muted">No active operators found. Contact admin.</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title mb-0">Bill operator IDs</h4>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>provider_id</th>
                                <th>Operator</th>
                                <th>service_id</th>
                                <th>Service</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($billProviders as $p)
                            <tr>
                                <td>{{ $p->id }}</td>
                                <td>{{ $p->provider_name }}</td>
                                <td>{{ $p->service_id }}</td>
                                <td>{{ $p->service_name }}</td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="4" class="text-center text-muted">No separate bill operators are active. Use the provider_id and service_id admin has enabled for BBPS.</td>
                            </tr>
                            @endforelse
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
    function postApiSetting(url, confirmText, onOk) {
        if (confirmText && !confirm(confirmText)) {
            return;
        }
        $.ajax({
            url: url,
            method: 'post',
            data: { _token: '{{ csrf_token() }}' },
            dataType: 'json'
        }).done(function (res) {
            if (res.type === 'success') {
                onOk(res);
            } else if (typeof Error_Msg === 'function') {
                Error_Msg('Error', res.message || 'Request failed', 'error');
            }
        }).fail(function () {
            if (typeof Error_Msg === 'function') {
                Error_Msg('Error', 'Request failed', 'error');
            }
        });
    }

    $('#generate_api_key_btn').on('click', function () {
        var hasKey = $.trim($('#api_key').val()) !== '';
        if (hasKey && !confirm('The old API key will stop working immediately. Continue?')) {
            return;
        }
        var $btn = $(this);
        $btn.prop('disabled', true).text('Generating...');
        $.ajax({
            url: '{{ url('users/api-settings/generate-key') }}',
            method: 'post',
            data: { _token: '{{ csrf_token() }}' },
            dataType: 'json',
            success: function (res) {
                if (res.type === 'success' && res.api_key) {
                    $('#api_key').val(res.api_key);
                    if (typeof Error_Msg === 'function') {
                        Error_Msg('Success', res.message, 'success');
                    } else {
                        alert(res.message);
                    }
                    window.location.reload();
                } else if (typeof Error_Msg === 'function') {
                    Error_Msg('Error', res.message || 'Could not generate key', 'error');
                }
            },
            error: function () {
                if (typeof Error_Msg === 'function') {
                    Error_Msg('Error', 'Could not generate key', 'error');
                }
            },
            complete: function () {
                $btn.prop('disabled', false).text('Regenerate API Key');
            }
        });
    });

    $('#generate_api_secret_btn').on('click', function () {
        postApiSetting('{{ route('apiSettingsGenerateSecret') }}', 'A new API secret will replace the old one. Continue?', function (res) {
            $('#api_secret_once').removeClass('d-none').text(res.message + ' Secret: ' + res.api_secret);
        });
    });

    $('#clear_api_secret_btn').on('click', function () {
        postApiSetting('{{ route('apiSettingsClearSecret') }}', 'API calls will work with the key alone again. Continue?', function () {
            window.location.reload();
        });
    });

    $('#generate_webhook_secret_btn').on('click', function () {
        postApiSetting('{{ route('apiSettingsWebhookSecret') }}', 'A new webhook secret will replace the old one. Continue?', function (res) {
            $('#webhook_secret_once').removeClass('d-none').text(res.message + ' Secret: ' + res.webhook_secret);
        });
    });

    $('#clear_webhook_secret_btn').on('click', function () {
        postApiSetting('{{ route('apiSettingsClearWebhookSecret') }}', 'Callbacks will continue without the secret header. Continue?', function () {
            window.location.reload();
        });
    });

    $('#test_webhook_btn').on('click', function () {
        postApiSetting('{{ route('apiSettingsTestWebhook') }}', 'A test callback will be sent to your saved URL. The wallet will not change. Continue?', function (res) {
            if (typeof Error_Msg === 'function') {
                Error_Msg('Webhook', res.message, 'success');
            }
        });
    });

    $(document).on('click', '.btn-retry-callback', function () {
        var id = $(this).data('id');
        if (!confirm('Resend this callback only? No recharge will be sent and the wallet will not change.')) {
            return;
        }
        $.post('{{ route('apiSettingsRetryCallback') }}', {_token: '{{ csrf_token() }}', id: id}, function (res) {
            if (typeof Error_Msg === 'function') {
                Error_Msg('Callback', res.message || 'Done', res.type === 'error' ? 'error' : 'success');
            }
            if (res.type === 'success') {
                window.location.reload();
            }
        });
    });

    $('#sandbox_test_btn').on('click', function () {
        postApiSetting('{{ route('apiSettingsSandboxTest') }}', '', function (res) {
            $('#sandbox_result').removeClass('d-none').text(JSON.stringify(res, null, 2));
        });
    });
</script>
@endsection
