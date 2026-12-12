@extends('layouts.master')
@section('title') Security @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Account @endslot
@slot('title') Security and Account Settings @endslot
@endcomponent

@if(session('success'))
    <div class="alert alert-success" style="white-space:pre-wrap;">{{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="alert alert-danger">{{ session('error') }}</div>
@endif
@if(!empty($codes))
    <div class="alert alert-warning">
        <strong>Backup codes, shown once:</strong>
        <div>{{ implode(' ', $codes) }}</div>
    </div>
@endif

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body">
            <h5>Change Password</h5>
            <p class="text-muted">Password change stays on your profile. The current password is required.</p>
            <a class="btn btn-primary" href="{{ url('users/profile/my-profile') }}">Open password change</a>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body">
            <h5>Two-Factor Authentication</h5>
            <p class="text-muted">Off by default. Password login is unchanged until you confirm a code. Authenticator apps only. SMS is not used.</p>
            <div class="mb-2">Status: <strong>{{ $twoFactor ? 'On' : 'Off' }}</strong></div>
            @if(! $twoFactor)
                <form method="POST" action="{{ route('userSecurityTwoFactorBegin') }}" class="mb-2">
                    @csrf
                    <input type="password" name="password" class="form-control mb-2" placeholder="Current password" required>
                    <button class="btn btn-outline-primary" type="submit">Start setup</button>
                </form>
                @if($pending)
                    <form method="POST" action="{{ route('userSecurityTwoFactorConfirm') }}">
                        @csrf
                        <input type="text" name="code" class="form-control mb-2" inputmode="numeric" maxlength="6" placeholder="6-digit authenticator code" required>
                        <button class="btn btn-primary" type="submit">Confirm and turn on</button>
                    </form>
                @endif
            @else
                <form method="POST" action="{{ route('userSecurityTwoFactorDisable') }}">
                    @csrf
                    <input type="password" name="password" class="form-control mb-2" placeholder="Current password" required>
                    <input type="text" name="code" class="form-control mb-2" placeholder="Authenticator or backup code" required>
                    <button class="btn btn-outline-danger" type="submit">Turn off</button>
                </form>
            @endif
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body">
            <h5>Active Sessions</h5>
            <p class="text-muted">This account uses one login key. Signing out other devices keeps this browser logged in and does not change the API key. The mobile app must log in again.</p>
            <form method="POST" action="{{ route('userSecuritySignOutOthers') }}">
                @csrf
                <input type="password" name="password" class="form-control mb-2" placeholder="Current password" required>
                <button class="btn btn-outline-danger" type="submit">Sign out other devices</button>
            </form>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body">
            <h5>API Access</h5>
            <p>API key: <strong>{{ $hasKey ? 'Generated' : 'Missing' }}</strong></p>
            <p>API access: <strong>{{ $apiEnabled ? 'Enabled' : 'Disabled' }}</strong></p>
            <p class="text-muted">Key rotation, enable or disable, and IP whitelist stay on API Settings. Rotating a key stops the old key immediately.</p>
            <a class="btn btn-primary" href="{{ url('users/api-settings') }}">Open API Settings</a>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body">
            <h5>Request Rate Limit</h5>
            <p class="text-muted">The server already allows 60 API requests per minute. Leave this empty to keep only that limit. A number from 10 to 60 adds a stricter personal cap. It does not raise the server limit.</p>
            <form method="POST" action="{{ route('userSecurityRate') }}">
                @csrf
                <input type="text" name="api_rate_per_minute" class="form-control mb-2" value="{{ $rate > 0 ? $rate : '' }}" placeholder="Empty or 10-60">
                <button class="btn btn-primary" type="submit">Save limit</button>
            </form>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body">
            <h5>IP Whitelist Management</h5>
            <p class="text-muted">API calls still use the saved whitelist. Blank, 0.0.0.0 and 1.1.1.1 stay blocked.</p>
            <a class="btn btn-outline-primary" href="{{ url('users/api-settings') }}">Manage IP whitelist</a>
        </div></div>
    </div>
</div>

<div class="card mt-3">
    <div class="card-header"><h4 class="card-title mb-0">Login History</h4></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
                <thead><tr><th>Time</th><th>Path</th><th>IP</th></tr></thead>
                <tbody>
                    @forelse($history as $row)
                        <tr>
                            <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                            <td>{{ $row->login_path ?: 'WEB' }}</td>
                            <td>{{ $row->ip_address ?: '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-center text-muted">No logins recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card mt-3">
    <div class="card-header"><h4 class="card-title mb-0">Suspicious Activity Alerts</h4></div>
    <div class="card-body">
        <p class="text-muted">A new login IP is recorded here. Login is not blocked.</p>
        <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
                <thead><tr><th>Time</th><th>New IP</th><th>Previous IP</th><th>Message</th></tr></thead>
                <tbody>
                    @forelse($alerts as $row)
                        <tr>
                            <td>{{ $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('d-m-Y h:i A') : '-' }}</td>
                            <td>{{ $row->ip_address }}</td>
                            <td>{{ $row->previous_ip ?: '-' }}</td>
                            <td>{{ $row->message }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted">No alerts.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
