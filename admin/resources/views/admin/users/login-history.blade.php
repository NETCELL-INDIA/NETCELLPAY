@extends('layouts.master')
@section('title') {{ $pageTitle ?? 'Login History' }} @endsection

@section('css')
<style>
.badge-pill-stat{display:inline-flex;align-items:center;gap:.35rem;min-width:120px;padding:8px 14px;border-radius:999px;font-weight:600;border:2px solid;margin:0 6px 8px 0;background:#fff;font-size:.85rem}
.stat-total{color:#0f766e;border-color:#0f766e}
.stat-users{color:#2563eb;border-color:#2563eb}
.stat-loc{color:#b45309;border-color:#b45309}
.stat-web{color:#475569;border-color:#475569}
.stat-app{color:#7c3aed;border-color:#7c3aed}
.date-chip{border:1px solid #dbe3ef;background:#f8fafc;border-radius:999px;padding:.25rem .7rem;font-size:.78rem;font-weight:600;cursor:pointer}
.date-chip:hover,.date-chip.active{background:#ecfdf5;border-color:#99f6e4;color:#065f46}
.login-badge{display:inline-block;padding:.2rem .55rem;border-radius:999px;font-size:.72rem;font-weight:700}
.login-web{background:#e2e8f0;color:#334155}
.login-app{background:#ede9fe;color:#6d28d9}
.login-other{background:#ffedd5;color:#c2410c}
.lh-map-pin{display:inline-flex;align-items:center;justify-content:center;color:#e03131;font-size:1.25rem;line-height:1;text-decoration:none}
.lh-map-pin:hover{color:#c92a2a;transform:translateY(-1px)}
.lh-map-pin.is-disabled{color:#adb5bd;cursor:default;pointer-events:none}
.lh-ip{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.82rem}
.lh-copy{border:0;background:transparent;color:#64748b;padding:0 0 0 .25rem}
.lh-copy:hover{color:#0f766e}
</style>
@endsection

@section('content')
@php
    $summary = $summary ?? ['total' => 0, 'users' => 0, 'with_location' => 0, 'web' => 0, 'app' => 0];
    $loginBy = $loginBy ?? '';
    $perPage = $perPage ?? 25;
    $colspan = !empty($staffOnly) ? 11 : 10;
@endphp

@component('components.breadcrumb')
@slot('li_1') {{ !empty($staffOnly) ? 'Employees' : 'Users' }} @endslot
@slot('title') {{ $pageTitle ?? 'Login History' }} @endslot
@endcomponent

<div class="card">
    <div class="card-body py-3">
        <form method="get" action="{{ $historyRoute ?? route('usersLoginHistory') }}" id="lhFilterForm" class="row g-3 align-items-end">
            <div class="col-md-2">
                <label class="form-label mb-0" for="mobile">Mobile Number</label>
                <input id="mobile" type="tel" name="mobile" class="form-control" maxlength="10" inputmode="numeric" pattern="[0-9]*" placeholder="10-digit mobile" value="{{ $mobile }}" autocomplete="tel">
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0" for="from_date">From Date</label>
                <input id="from_date" type="date" name="from_date" class="form-control" value="{{ $fromDate }}" autocomplete="off">
                <div class="mt-1 d-flex flex-wrap gap-1">
                    <button type="button" class="date-chip" data-range="today">Today</button>
                    <button type="button" class="date-chip" data-range="yesterday">Yesterday</button>
                    <button type="button" class="date-chip" data-range="7">7 days</button>
                </div>
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0" for="to_date">To Date</label>
                <input id="to_date" type="date" name="to_date" class="form-control" value="{{ $toDate }}" autocomplete="off">
            </div>
            <div class="col-md-2">
                <label class="form-label mb-0" for="login_by">Login By</label>
                <select id="login_by" name="login_by" class="form-select" autocomplete="off">
                    <option value="" @selected($loginBy === '' || $loginBy === 'ALL')>All</option>
                    <option value="WEB" @selected($loginBy === 'WEB')>WEB</option>
                    <option value="APP" @selected($loginBy === 'APP')>APP</option>
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label mb-0" for="show">Show</label>
                <select id="show" name="show" class="form-select" autocomplete="off">
                    @foreach([10, 25, 50, 100] as $n)
                        <option value="{{ $n }}" @selected((int)$perPage === $n)>{{ $n }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-auto d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-success">
                    <i class="ri-search-line me-1"></i> Search
                </button>
                <a href="{{ $historyRoute ?? route('usersLoginHistory') }}" class="btn btn-soft-secondary">Reset</a>
                <button type="submit" name="export" value="1" class="btn btn-info">
                    <i class="ri-download-2-line me-1"></i> CSV
                </button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h5 class="card-title mb-0">Login records</h5>
        <span class="text-muted small">{{ $fromDate }} → {{ $toDate }}</span>
    </div>
    <div class="card-body">
        <div class="mb-3">
            <span class="badge-pill-stat stat-total">Total : {{ $summary['total'] ?? 0 }}</span>
            <span class="badge-pill-stat stat-users">Users : {{ $summary['users'] ?? 0 }}</span>
            <span class="badge-pill-stat stat-loc">With location : {{ $summary['with_location'] ?? 0 }}</span>
            <span class="badge-pill-stat stat-web">WEB : {{ $summary['web'] ?? 0 }}</span>
            <span class="badge-pill-stat stat-app">APP : {{ $summary['app'] ?? 0 }}</span>
        </div>
        <div class="table-responsive">
            <table class="table table-bordered table-nowrap mb-0 align-middle">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>Name</th>
                        @if(!empty($staffOnly))<th>Role</th>@endif
                        <th>Mobile</th>
                        <th>IP Address</th>
                        <th>Login By</th>
                        <th>Date Time</th>
                        <th>Device</th>
                        <th>Lat / Lng</th>
                        <th class="text-center">Map</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $row)
                        @php
                            $by = strtoupper((string) ($row->login_by ?? 'WEB'));
                            $badge = $by === 'APP' ? 'login-app' : ($by === 'WEB' ? 'login-web' : 'login-other');
                        @endphp
                        <tr>
                            <td>{{ $logs->firstItem() + $loop->index }}</td>
                            <td>
                                <div class="fw-semibold">{{ $row->display_name ?: '-' }}</div>
                            </td>
                            @if(!empty($staffOnly))
                                <td>{{ $row->role_name ?: '-' }}</td>
                            @endif
                            <td>{{ $row->mobile_number ?: '-' }}</td>
                            <td>
                                <span class="lh-ip">{{ $row->ip_address ?: '-' }}</span>
                                @if(!empty($row->ip_address))
                                    <button type="button" class="lh-copy js-copy-ip" data-ip="{{ $row->ip_address }}" title="Copy IP">
                                        <i class="ri-file-copy-line"></i>
                                    </button>
                                @endif
                            </td>
                            <td><span class="login-badge {{ $badge }}">{{ $by }}</span></td>
                            <td>{{ $row->display_time }}</td>
                            <td class="small text-muted" style="max-width:180px;white-space:normal">{{ $row->device_label ?? '-' }}</td>
                            <td class="small">
                                @if(!empty($row->maps_url))
                                    {{ $row->latitude }}<br>{{ $row->longitude }}
                                @else
                                    -
                                @endif
                            </td>
                            <td class="text-center">
                                @if(!empty($row->maps_url))
                                    <a class="lh-map-pin" href="{{ $row->maps_url }}" target="_blank" rel="noopener noreferrer" title="Open in Google Maps">
                                        <i class="ri-map-pin-2-fill"></i>
                                    </a>
                                @else
                                    <span class="lh-map-pin is-disabled" title="{{ strtoupper((string)($row->login_by ?? '')) === 'APP' ? 'App did not send GPS on login' : 'Location not available' }}">
                                        <i class="ri-map-pin-2-fill"></i>
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $colspan }}" class="text-center text-muted py-5">
                                <div class="mb-1"><i class="ri-history-line" style="font-size:1.6rem"></i></div>
                                No login history found for selected filters
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @if($logs->hasPages() || $logs->total() > 0)
        <div class="card-footer d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="text-muted small">
                Showing {{ $logs->firstItem() ?: 0 }} to {{ $logs->lastItem() ?: 0 }} of {{ $logs->total() }} entries
            </div>
            {{ $logs->links() }}
        </div>
    @endif
</div>
@endsection

@section('script')
<script>
function ymd(d) {
    var m = String(d.getMonth() + 1).padStart(2, '0');
    var day = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + m + '-' + day;
}

$('#mobile').on('input', function () {
    this.value = this.value.replace(/\D+/g, '').slice(0, 10);
});

$('.date-chip').on('click', function () {
    var range = $(this).data('range');
    var today = new Date();
    var from = new Date(today);
    var to = new Date(today);
    if (range === 'yesterday') {
        from.setDate(from.getDate() - 1);
        to.setDate(to.getDate() - 1);
    } else if (range === 7 || range === '7') {
        from.setDate(from.getDate() - 6);
    }
    $('#from_date').val(ymd(from));
    $('#to_date').val(ymd(to));
    $('.date-chip').removeClass('active');
    $(this).addClass('active');
    $('#lhFilterForm').trigger('submit');
});

$(document).on('click', '.js-copy-ip', function () {
    var ip = String($(this).data('ip') || '');
    if (!ip) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(ip);
    } else {
        var ta = document.createElement('textarea');
        ta.value = ip;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
    }
    if (window.Swal) {
        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'IP copied', showConfirmButton: false, timer: 1000 });
    }
});
</script>
@endsection
