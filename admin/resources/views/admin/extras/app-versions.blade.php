@extends('layouts.master')
@section('title') App Versions @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Extras @endslot
@slot('title') App Versions @endslot
@endcomponent

<div class="card" style="border-top: 3px solid #175CD3;">
    <div class="card-header"><h4 class="card-title mb-0">ಯಾವ user ಯಾವ Android app version ಬಳಸುತ್ತಿದ್ದಾರೆ</h4></div>
    <div class="card-body">
        <p class="text-muted mb-3">Login / Home API ಬಂದಾಗ version save ಆಗುತ್ತದೆ. ಹಳೆಯ app ಕಳುಹಿಸದಿದ್ದರೆ <strong>Old / Unknown</strong>.</p>

        <div class="row g-2 mb-3">
            <div class="col-md-2">
                <div class="border rounded p-2">
                    <div class="text-muted small">Total users</div>
                    <div class="fs-5 fw-semibold">{{ $totalUsers }}</div>
                </div>
            </div>
            @foreach($counts as $row)
            <div class="col-md-2">
                <div class="border rounded p-2">
                    <div class="text-muted small">{{ $row->app_version }}</div>
                    <div class="fs-5 fw-semibold">{{ $row->cnt }}</div>
                </div>
            </div>
            @endforeach
            <div class="col-md-2">
                <div class="border rounded p-2">
                    <div class="text-muted small">Old / Unknown</div>
                    <div class="fs-5 fw-semibold">{{ $unknownCount }}</div>
                </div>
            </div>
        </div>

        <form method="get" class="row g-2 align-items-end mb-3">
            <div class="col-md-3">
                <label class="form-label mb-0" for="keyword">User / Mobile</label>
                <input class="form-control" id="keyword" name="keyword" value="{{ $filters['keyword'] ?? '' }}" placeholder="ID / mobile / name">
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0" for="role_id">Role</label>
                <select class="form-select" id="role_id" name="role_id">
                    <option value="0">All</option>
                    @foreach($roles as $role)
                    <option value="{{ $role->id }}" @selected((int)($filters['role_id'] ?? 0) === (int)$role->id)>{{ $role->role_name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0" for="app_version">App Version</label>
                <select class="form-select" id="app_version" name="app_version">
                    <option value="all" @selected(($filters['app_version'] ?? 'all') === 'all')>All</option>
                    @foreach($counts as $row)
                    <option value="{{ $row->app_version }}" @selected(($filters['app_version'] ?? '') === $row->app_version)>{{ $row->app_version }} ({{ $row->cnt }})</option>
                    @endforeach
                    <option value="unknown" @selected(($filters['app_version'] ?? '') === 'unknown')>Old / Unknown</option>
                </select>
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary w-100" type="submit">Filter</button>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>User ID</th>
                        <th>Name</th>
                        <th>Mobile</th>
                        <th>Role</th>
                        <th>App Version</th>
                        <th>Device</th>
                        <th>Updated</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $row)
                    @php
                        $userCode = \App\Common::buildUserCode((int) $row->role_id, $roleSeqMap[(int) $row->id] ?? \App\Common::getUserRoleSequence((int) $row->id, (int) $row->role_id));
                        $firstName = trim((string) ($row->first_name ?? ''));
                        $lastName = trim((string) ($row->last_name ?? ''));
                        if ($lastName !== '' && strcasecmp($lastName, $firstName) === 0) {
                            $lastName = '';
                        }
                        $fullName = trim($firstName.' '.$lastName);
                        if ($fullName === '') {
                            $fullName = $row->outlet_name ?? '-';
                        }
                    @endphp
                    <tr>
                        <td>{{ $userCode }}</td>
                        <td>
                            {{ $fullName }}
                            @if(!empty($row->outlet_name) && $fullName !== $row->outlet_name)
                            <div class="text-muted small">{{ $row->outlet_name }}</div>
                            @endif
                        </td>
                        <td>{{ $row->mobile_number }}</td>
                        <td>{{ $row->role_name ?: '-' }}</td>
                        <td>
                            @if(\App\Http\Controllers\Admin\AppVersionController::formatLabel($row) === 'Old / Unknown')
                                <span class="badge text-bg-warning">Old / Unknown</span>
                            @else
                                <span class="badge text-bg-success">{{ \App\Http\Controllers\Admin\AppVersionController::formatLabel($row) }}</span>
                            @endif
                        </td>
                        <td>{{ $row->last_device_name ?? '-' }}</td>
                        <td>{{ !empty($row->app_version_updated_at) ? \Carbon\Carbon::parse($row->app_version_updated_at)->format('d-m-Y H:i') : '-' }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="text-center text-muted">No users match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $users->links() }}</div>
    </div>
</div>
@endsection
