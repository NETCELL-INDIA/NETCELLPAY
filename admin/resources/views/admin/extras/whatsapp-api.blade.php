@extends('layouts.master')
@section('title') WhatsApp API @endsection
@section('css')
<style>
.wa-chip{display:inline-flex;align-items:center;gap:.25rem;border:1px solid #dbe3ef;background:#f8fafc;color:#0f766e;border-radius:999px;padding:.2rem .65rem;font-size:.75rem;font-weight:600;cursor:pointer;user-select:none;margin:.15rem}
.wa-chip:hover{background:#ecfdf5;border-color:#99f6e4}
.wa-status-ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}
.wa-status-bad{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412}
.wa-preview{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.75rem;white-space:pre-wrap;word-break:break-all;background:#0f172a;color:#e2e8f0;border-radius:.65rem;padding:.85rem 1rem;min-height:72px}
.wa-help code{font-size:.78rem}
</style>
@endsection
@section('content')
@php
    $configured = trim((string) ($url ?? '')) !== '' && trim((string) ($url ?? '')) !== '0';
@endphp
@component('components.breadcrumb')
@slot('li_1') Extras @endslot
@slot('title') WhatsApp API @endslot
@endcomponent

<div class="row g-3 mb-1">
    <div class="col-12">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 p-3 rounded {{ $configured ? 'wa-status-ok' : 'wa-status-bad' }}">
            <div>
                <div class="fw-semibold">
                    <i class="ri-whatsapp-line me-1"></i>
                    {{ $configured ? 'WhatsApp API configured' : 'WhatsApp API not configured' }}
                </div>
                <div class="small mt-1 opacity-75">
                    Used for login OTP, user alerts and template sends.
                    Method: <strong>{{ $method ?? 'GET' }}</strong>
                </div>
            </div>
            <a href="{{ route('whatsappTemplatePage') }}" class="btn btn-sm {{ $configured ? 'btn-success' : 'btn-warning' }}">
                <i class="ri-file-list-3-line me-1"></i> Template List
            </a>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header align-items-center d-flex">
                <h4 class="card-title mb-0 flex-grow-1">API Settings</h4>
            </div>
            <div class="card-body">
                <div class="wa-help text-muted mb-3" style="font-size:.85rem">
                    Put placeholders in the Request URL:
                    <code>{MOB}</code>, <code>{MSG}</code>, <code>{TMP_ID}</code>,
                    <code>{IMG}</code> / <code>{MEDIA_URL}</code>.
                    Image goes in the URL — not inside message text.
                </div>
                <form id="whatsappApiForm" autocomplete="off">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="whatsapp_api_method">API Method <span class="text-danger">*</span></label>
                            <select class="form-select" name="whatsapp_api_method" id="whatsapp_api_method" autocomplete="off">
                                <option value="GET" @selected(($method ?? '') === 'GET')>GET</option>
                                <option value="POST" @selected(($method ?? '') === 'POST')>POST</option>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="whatsapp_request_url">Request URL <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="text" class="form-control" name="whatsapp_request_url" id="whatsapp_request_url" value="{{ $url }}" placeholder="https://example.com/wa?mobile={MOB}&message={MSG}" autocomplete="off">
                                <button type="button" class="btn btn-outline-secondary" id="btnCopyUrl" title="Copy URL">Copy</button>
                            </div>
                            <div class="mt-2">
                                <span class="text-muted small me-1">Insert:</span>
                                <button type="button" class="wa-chip" data-token="{MOB}">{MOB}</button>
                                <button type="button" class="wa-chip" data-token="{MSG}">{MSG}</button>
                                <button type="button" class="wa-chip" data-token="{TMP_ID}">{TMP_ID}</button>
                                <button type="button" class="wa-chip" data-token="{IMG}">{IMG}</button>
                                <button type="button" class="wa-chip" data-token="{MEDIA_URL}">{MEDIA_URL}</button>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3 d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-primary" id="btnSaveApi">
                            <i class="ri-save-line me-1"></i> Save API
                        </button>
                        <button type="button" class="btn btn-soft-secondary" id="btnPreviewUrl">
                            Preview URL
                        </button>
                    </div>
                    <div class="mt-3 d-none" id="urlPreviewWrap">
                        <label class="form-label mb-1" for="urlPreview">Built URL preview</label>
                        <div class="wa-preview" id="urlPreview"></div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header align-items-center d-flex">
                <h4 class="card-title mb-0 flex-grow-1">Send Test</h4>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="test_mobile">Mobile Number <span class="text-danger">*</span></label>
                    <input type="tel" class="form-control" id="test_mobile" name="test_mobile" maxlength="12" inputmode="numeric" pattern="[0-9]*" placeholder="10-digit mobile" autocomplete="tel">
                    <div class="form-text">10 digits. 91 prefix is accepted.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="test_tmp_id">Template ID</label>
                    <input type="text" class="form-control" id="test_tmp_id" name="test_tmp_id" placeholder="Optional gateway template id" autocomplete="off">
                </div>
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center">
                        <label class="form-label mb-0" for="test_message">Message</label>
                        <span class="small text-muted" id="testMsgCount">0</span>
                    </div>
                    <textarea class="form-control mt-1" id="test_message" name="test_message" rows="4" placeholder="Netcell Pay WhatsApp API test message"></textarea>
                </div>
                <div class="mb-3 form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="test_attach_logo" value="1">
                    <label class="form-check-label" for="test_attach_logo">Send with company logo</label>
                </div>
                <button type="button" class="btn btn-success w-100" id="btnTestSend">
                    <i class="ri-whatsapp-line"></i> Send Test
                </button>
                <pre class="mt-3 mb-0 p-2 bg-light border rounded d-none" id="testResult" style="white-space:pre-wrap;font-size:.78rem;max-height:180px;overflow:auto;"></pre>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="{{ URL::asset('assets/libs/sweetalert2/sweetalert2.min.js') }}"></script>
<script>
function notify(title, text, icon) {
    Swal.fire({
        title: title,
        text: text,
        icon: icon,
        customClass: { confirmButton: 'btn btn-primary w-xs mt-2' },
        buttonsStyling: false,
        showCloseButton: true
    });
}

function normalizeMobile(v) {
    v = String(v || '').replace(/\D+/g, '');
    if (v.length === 12 && v.indexOf('91') === 0) v = v.slice(2);
    return v;
}

function insertAtCursor(input, token) {
    var start = input.selectionStart || 0;
    var end = input.selectionEnd || 0;
    var val = input.value || '';
    input.value = val.slice(0, start) + token + val.slice(end);
    var pos = start + token.length;
    input.focus();
    input.setSelectionRange(pos, pos);
}

function buildPreviewUrl() {
    var url = $('#whatsapp_request_url').val() || '';
    var mobile = normalizeMobile($('#test_mobile').val()) || '9876543210';
    var msg = $('#test_message').val() || 'Netcell Pay WhatsApp API test message';
    var tmp = $('#test_tmp_id').val() || 'TMP_DEMO';
    return url
        .replaceAll('{MOB}', mobile)
        .replaceAll('{MSG}', encodeURIComponent(msg))
        .replaceAll('{TMP_ID}', encodeURIComponent(tmp))
        .replaceAll('{TMPID}', encodeURIComponent(tmp))
        .replaceAll('{IMG}', '')
        .replaceAll('{MEDIA_URL}', '')
        .replaceAll('{MEDIA}', '')
        .replaceAll('{IMAGE}', '')
        .replaceAll('{FILE}', '')
        .replaceAll('{LOGO}', '');
}

$('#test_message').on('input', function () {
    $('#testMsgCount').text((this.value || '').length + ' chars');
}).trigger('input');

$('#test_mobile').on('input', function () {
    this.value = this.value.replace(/\D+/g, '').slice(0, 12);
});

$('.wa-chip').on('click', function () {
    insertAtCursor(document.getElementById('whatsapp_request_url'), $(this).data('token'));
});

$('#btnCopyUrl').on('click', function () {
    var url = $('#whatsapp_request_url').val() || '';
    if (!url) {
        notify('Error', 'Nothing to copy', 'error');
        return;
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(function () {
            notify('Copied', 'Request URL copied', 'success');
        });
    } else {
        var input = document.getElementById('whatsapp_request_url');
        input.select();
        document.execCommand('copy');
        notify('Copied', 'Request URL copied', 'success');
    }
});

$('#btnPreviewUrl').on('click', function () {
    var url = $('#whatsapp_request_url').val() || '';
    if (!url.trim()) {
        notify('Error', 'Enter Request URL first', 'error');
        return;
    }
    $('#urlPreview').text(buildPreviewUrl());
    $('#urlPreviewWrap').removeClass('d-none');
});

$('#btnSaveApi').on('click', function () {
    var btn = $(this);
    var url = ($('#whatsapp_request_url').val() || '').trim();
    if (!url) {
        notify('Error', 'Request URL is required', 'error');
        return;
    }
    btn.prop('disabled', true).html('<i class="ri-loader-4-line"></i> Saving...');
    $.ajax({
        url: '{{ route("whatsappApiSave") }}',
        method: 'post',
        data: $('#whatsappApiForm').serialize(),
        success: function (data) {
            btn.prop('disabled', false).html('<i class="ri-save-line me-1"></i> Save API');
            notify(data.type === 'success' ? 'Success' : 'Error', data.message, data.type === 'success' ? 'success' : 'error');
            if (data.type === 'success') {
                setTimeout(function () { window.location.reload(); }, 700);
            }
        },
        error: function () {
            btn.prop('disabled', false).html('<i class="ri-save-line me-1"></i> Save API');
            notify('Error', 'Unable to save WhatsApp API', 'error');
        }
    });
});

$('#btnTestSend').on('click', function () {
    var btn = $(this);
    var mobile = normalizeMobile($('#test_mobile').val());
    if (mobile.length !== 10) {
        notify('Error', 'Enter a valid 10-digit mobile number', 'error');
        return;
    }
    btn.prop('disabled', true).text('Sending...');
    $('#testResult').addClass('d-none').text('');
    $.ajax({
        url: '{{ route("whatsappApiTest") }}',
        method: 'post',
        data: {
            _token: '{{ csrf_token() }}',
            mobile: mobile,
            tmp_id: $('#test_tmp_id').val(),
            message: $('#test_message').val(),
            attach_logo: $('#test_attach_logo').is(':checked') ? 1 : 0
        },
        success: function (data) {
            btn.prop('disabled', false).html('<i class="ri-whatsapp-line"></i> Send Test');
            notify(data.type === 'success' ? 'Success' : 'Error', data.message, data.type === 'success' ? 'success' : 'error');
            if (data.preview_url) {
                $('#testResult').removeClass('d-none').text(data.preview_url);
            } else if (data.response) {
                $('#testResult').removeClass('d-none').text('HTTP ' + (data.http_code || '-') + '\n' + data.response);
            }
        },
        error: function () {
            btn.prop('disabled', false).html('<i class="ri-whatsapp-line"></i> Send Test');
            notify('Error', 'Unable to send test message', 'error');
        }
    });
});
</script>
@endsection
