@extends('layouts.master')
@section('title') WhatsApp Template List @endsection
@section('css')
<link href="https://cdn.datatables.net/1.11.5/css/dataTables.bootstrap5.min.css" rel="stylesheet" type="text/css" />
<link href="https://cdn.datatables.net/responsive/2.2.9/css/responsive.bootstrap.min.css" rel="stylesheet" type="text/css" />
<style>
.wa-chip{display:inline-flex;align-items:center;border:1px solid #dbe3ef;background:#f8fafc;color:#0f766e;border-radius:999px;padding:.18rem .55rem;font-size:.72rem;font-weight:600;cursor:pointer;user-select:none;margin:.12rem}
.wa-chip:hover{background:#ecfdf5;border-color:#99f6e4}
.wa-preview-box{background:#f0fdf4;border:1px solid #bbf7d0;border-radius:.75rem;padding:.85rem 1rem;white-space:pre-wrap;min-height:88px;font-size:.9rem;color:#14532d}
.wa-status-ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}
.wa-status-bad{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412}
.wa-action .btn{padding:.2rem .45rem}
#scroll-vertical td{vertical-align:middle}
</style>
@endsection
@section('content')
@php
    $waUrl = trim((string) ($whatsappUrl ?? ''));
    $waConfigured = $waUrl !== '' && $waUrl !== '0';
@endphp
@component('components.breadcrumb')
@slot('li_1') Extras @endslot
@slot('title') WhatsApp Template List @endslot
@endcomponent

<div class="row g-3 mb-1">
    <div class="col-12">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 p-3 rounded {{ $waConfigured ? 'wa-status-ok' : 'wa-status-bad' }}">
            <div>
                <div class="fw-semibold">
                    <i class="ri-whatsapp-line me-1"></i>
                    {{ $waConfigured ? 'Ready to send — API is configured' : 'Set WhatsApp API before sending templates' }}
                </div>
                <div class="small mt-1 opacity-75">
                    Placeholders: {NAME} {OTP} {MOBILE} {PASSWORD} {PIN} · Logo/image switches are per template.
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('whatsappApiPage') }}" class="btn btn-sm {{ $waConfigured ? 'btn-soft-success' : 'btn-warning' }}">
                    <i class="ri-settings-3-line me-1"></i> WhatsApp API
                </a>
                <button type="button" class="btn btn-sm btn-primary" id="btnCreate">
                    <i class="ri-add-line me-1"></i> Create New
                </button>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header align-items-center d-flex flex-wrap gap-2">
                <h4 class="card-title mb-0 flex-grow-1">Templates</h4>
                <div class="d-flex flex-wrap gap-2">
                    <input type="search" class="form-control form-control-sm" id="tplSearch" placeholder="Search category / id / content" style="min-width:220px" autocomplete="off">
                    <select class="form-select form-select-sm" id="tplStatusFilter" style="width:140px" autocomplete="off">
                        <option value="">All status</option>
                        <option value="1">Active</option>
                        <option value="0">Deactive</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-soft-secondary" id="btnRefreshList" title="Refresh">
                        <i class="ri-refresh-line"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <div id="list_result">
                    <h4 class="text-center text-secondary my-3">Loading...</h4>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="detailsModal" class="modal" tabindex="-1" aria-labelledby="detailsModalLabel" aria-hidden="true" style="display:none;">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="detailsModalLabel">Create Template</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="#" method="POST" id="edit_details_form" enctype="multipart/form-data" autocomplete="off">
                @csrf
                <div class="modal-body">
                    <input type="hidden" name="edit_id" id="edit_id" value="0">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="slug">Category <span class="text-danger">*</span></label>
                            <select class="form-select" name="slug" id="slug" required autocomplete="off">
                                <option value="">Select Category</option>
                                @forelse($categories as $item)
                                    <option value="{{ $item->slug }}">{{ $item->category_name }}</option>
                                @empty
                                    <option value="otp">OTP</option>
                                    <option value="create_user">Create User</option>
                                    <option value="fund_receive">Fund Receive</option>
                                    <option value="fund_reverse">Fund Reverse</option>
                                    <option value="forgot_password">Forgot Password</option>
                                @endforelse
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="template_id">Template ID <span class="text-danger">*</span></label>
                            <input type="text" name="template_id" id="template_id" class="form-control" required autocomplete="off">
                        </div>
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center">
                                <label class="form-label mb-0" for="msg_content">Content <span class="text-danger">*</span></label>
                                <span class="small text-muted" id="contentCount">0</span>
                            </div>
                            <textarea name="content" id="msg_content" class="form-control mt-1" rows="5" required></textarea>
                            <div class="mt-2">
                                <span class="text-muted small me-1">Insert:</span>
                                @foreach(['{NAME}','{OTP}','{MOBILE}','{PASSWORD}','{PIN}','{AMOUNT}','{TYPE}','{BY}','{CURRENT_BALANCE}'] as $token)
                                    <button type="button" class="wa-chip js-insert-token" data-token="{{ $token }}">{{ $token }}</button>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" role="switch" name="attach_logo" id="attach_logo" value="1">
                                <label class="form-check-label" for="attach_logo">Send with company logo</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="attach_image" id="attach_image" value="1">
                                <label class="form-check-label" for="attach_image">Send with template image</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="status">Status</label>
                            <select class="form-select status" name="status" id="status" autocomplete="off">
                                <option value="1">Active</option>
                                <option value="0">Deactive</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="image">Template image (manual)</label>
                            <input type="file" class="form-control" name="image" id="image" accept="image/png,image/jpeg,image/webp,image/gif">
                            <div class="mt-2 d-none" id="imagePreviewWrap">
                                <img src="" alt="Template preview" id="imagePreview" style="max-height:72px;max-width:160px;object-fit:contain;border:1px solid #e9ebec;border-radius:8px;background:#fff;padding:4px;">
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" name="remove_image" id="remove_image" value="1">
                                    <label class="form-check-label" for="remove_image">Remove image</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="livePreview">Live preview</label>
                            <div class="wa-preview-box" id="livePreview">Your message preview will appear here.</div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary" id="edit_details_btn">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="sendModal" class="modal" tabindex="-1" aria-labelledby="sendModalLabel" aria-hidden="true" style="display:none;">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="sendModalLabel">Send WhatsApp</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="send_id">
                <div class="mb-3 p-2 rounded border bg-light">
                    <div class="small text-muted">Template</div>
                    <div class="fw-semibold" id="send_template_label">—</div>
                    <div class="small mt-1 text-muted" id="send_template_preview" style="white-space:pre-wrap"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="send_mobile">Mobile Number <span class="text-danger">*</span></label>
                    <input type="tel" class="form-control" id="send_mobile" name="send_mobile" maxlength="12" inputmode="numeric" pattern="[0-9]*" placeholder="10-digit mobile" autocomplete="tel">
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="send_attach_logo" value="1">
                    <label class="form-check-label" for="send_attach_logo">Send with company logo</label>
                </div>
                <div class="form-check form-switch mt-2">
                    <input class="form-check-input" type="checkbox" role="switch" id="send_attach_image" value="1">
                    <label class="form-check-label" for="send_attach_image">Send with template image</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-success" id="btnDoSend"><i class="ri-whatsapp-line"></i> Send</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap5.min.js"></script>
<script>
var tplTable = null;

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

function insertToken(token) {
    var input = document.getElementById('msg_content');
    var start = input.selectionStart || 0;
    var end = input.selectionEnd || 0;
    var val = input.value || '';
    input.value = val.slice(0, start) + token + val.slice(end);
    var pos = start + token.length;
    input.focus();
    input.setSelectionRange(pos, pos);
    updateLivePreview();
}

function updateLivePreview() {
    var text = ($('#msg_content').val() || '').trim();
    $('#contentCount').text((text.length || 0) + ' chars');
    if (!text) {
        $('#livePreview').text('Your message preview will appear here.');
        return;
    }
    $('#livePreview').text(text
        .replaceAll('{NAME}', 'Ramesh')
        .replaceAll('{OTP}', '482913')
        .replaceAll('{MOBILE}', '9876543210')
        .replaceAll('{PASSWORD}', 'Abc@123')
        .replaceAll('{PIN}', '1234')
        .replaceAll('{AMOUNT}', '500.00')
        .replaceAll('{TYPE}', 'credited')
        .replaceAll('{BY}', 'Admin')
        .replaceAll('{CURRENT_BALANCE}', '1250.00')
        .replaceAll('{LOGO}', '')
        .replaceAll('{LOGO_URL}', '')
        .replaceAll('{IMG}', '')
    );
}

function applyClientFilters() {
    var q = ($('#tplSearch').val() || '').toLowerCase().trim();
    var st = $('#tplStatusFilter').val();
    $('#scroll-vertical tbody tr').each(function () {
        var row = $(this);
        var hay = (row.text() || '').toLowerCase();
        var rowStatus = String(row.data('status') || '');
        var okSearch = !q || hay.indexOf(q) !== -1;
        var okStatus = !st || rowStatus === st;
        row.toggle(okSearch && okStatus);
    });
}

function fetchAll() {
    $('#list_result').html('<h4 class="text-center text-secondary my-3">Loading...</h4>');
    $.ajax({
        url: '{{ route("whatsappTemplateList") }}',
        method: 'post',
        data: { _token: '{{ csrf_token() }}' },
        success: function (res) {
            $('#list_result').html(res);
            if ($.fn.DataTable && $.fn.DataTable.isDataTable('#scroll-vertical')) {
                $('#scroll-vertical').DataTable().destroy();
            }
            if ($('#scroll-vertical').length) {
                tplTable = $('#scroll-vertical').DataTable({
                    paging: true,
                    pageLength: 10,
                    order: [],
                    columnDefs: [{ orderable: false, targets: -1 }]
                });
            }
            applyClientFilters();
        },
        error: function () {
            $('#list_result').html('<h4 class="text-center text-danger my-3">Failed to load templates</h4>');
        }
    });
}

function resetForm() {
    $('#edit_details_form')[0].reset();
    $('#edit_id').val(0);
    $('#attach_logo').prop('checked', false);
    $('#attach_image').prop('checked', false);
    $('#remove_image').prop('checked', false);
    $('#imagePreview').attr('src', '');
    $('#imagePreviewWrap').addClass('d-none');
    $('#status').val('1');
    updateLivePreview();
}

$('#btnCreate').on('click', function () {
    resetForm();
    $('#detailsModalLabel').text('Create Template');
    $('#detailsModal').modal('show');
});

$('#btnRefreshList').on('click', fetchAll);
$('#tplSearch').on('input', applyClientFilters);
$('#tplStatusFilter').on('change', applyClientFilters);
$('#msg_content').on('input', updateLivePreview);
$(document).on('click', '.js-insert-token', function () {
    insertToken($(this).data('token'));
});

$(document).on('click', '.sendTemplate', function (e) {
    e.preventDefault();
    var id = $(this).data('id');
    $.post('{{ route("whatsappTemplateGet") }}', { id: id, _token: '{{ csrf_token() }}' }, function (data) {
        if (data.type !== 'success') {
            notify('Error', data.message, 'error');
            return;
        }
        $('#send_id').val(id);
        $('#send_mobile').val('');
        $('#send_attach_logo').prop('checked', Number(data.data.attach_logo) === 1);
        $('#send_attach_image').prop('checked', Number(data.data.attach_image) === 1);
        $('#send_template_label').text((data.data.slug || '') + ' · ' + (data.data.template_id || ''));
        $('#send_template_preview').text(data.data.content || '');
        $('#sendModal').modal('show');
    });
});

$(document).on('click', '.editDetails', function (e) {
    e.preventDefault();
    var id = $(this).data('id');
    $.post('{{ route("whatsappTemplateGet") }}', { id: id, _token: '{{ csrf_token() }}' }, function (data) {
        if (data.type !== 'success') {
            notify('Error', data.message, 'error');
            return;
        }
        $('#slug').val(data.data.slug);
        $('#template_id').val(data.data.template_id);
        $('#msg_content').val(data.data.content);
        $('#edit_id').val(data.data.id);
        $('#status').val(String(data.data.status));
        $('#attach_logo').prop('checked', Number(data.data.attach_logo) === 1);
        $('#attach_image').prop('checked', Number(data.data.attach_image) === 1);
        $('#remove_image').prop('checked', false);
        $('#image').val('');
        if (data.data.image_url) {
            $('#imagePreview').attr('src', data.data.image_url);
            $('#imagePreviewWrap').removeClass('d-none');
        } else {
            $('#imagePreview').attr('src', '');
            $('#imagePreviewWrap').addClass('d-none');
        }
        updateLivePreview();
        $('#detailsModalLabel').text('Edit Template');
        $('#detailsModal').modal('show');
    });
});

$(document).on('click', '.deleteData', function (e) {
    e.preventDefault();
    var id = $(this).data('id');
    Swal.fire({
        title: 'Delete this template?',
        text: 'This cannot be undone.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, delete'
    }).then(function (result) {
        if (!result.isConfirmed) return;
        $.post('{{ route("whatsappTemplateDelete") }}', { id: id, _token: '{{ csrf_token() }}' }, function (data) {
            notify(data.type === 'success' ? 'Deleted' : 'Error', data.message, data.type === 'success' ? 'success' : 'error');
            if (data.type === 'success') fetchAll();
        });
    });
});

$('#send_mobile').on('input', function () {
    this.value = this.value.replace(/\D+/g, '').slice(0, 12);
});

$('#btnDoSend').on('click', function () {
    var btn = $(this);
    var mobile = normalizeMobile($('#send_mobile').val());
    if (mobile.length !== 10) {
        notify('Error', 'Enter a valid 10-digit mobile number', 'error');
        return;
    }
    btn.prop('disabled', true).text('Sending...');
    $.post('{{ route("whatsappTemplateSend") }}', {
        _token: '{{ csrf_token() }}',
        id: $('#send_id').val(),
        mobile: mobile,
        attach_logo: $('#send_attach_logo').is(':checked') ? 1 : 0,
        attach_image: $('#send_attach_image').is(':checked') ? 1 : 0
    }, function (data) {
        btn.prop('disabled', false).html('<i class="ri-whatsapp-line"></i> Send');
        notify(data.type === 'success' ? 'Sent' : 'Error', data.message, data.type === 'success' ? 'success' : 'error');
        if (data.type === 'success') $('#sendModal').modal('hide');
    }).fail(function () {
        btn.prop('disabled', false).html('<i class="ri-whatsapp-line"></i> Send');
        notify('Error', 'Unable to send', 'error');
    });
});

$('#edit_details_form').on('submit', function (e) {
    e.preventDefault();
    var btn = $('#edit_details_btn');
    btn.prop('disabled', true).text('Please wait...');
    var fd = new FormData(this);
    if (!$('#attach_logo').is(':checked')) fd.set('attach_logo', '0');
    if (!$('#attach_image').is(':checked')) fd.set('attach_image', '0');
    $.ajax({
        url: '{{ route("whatsappTemplateUpdate") }}',
        method: 'post',
        data: fd,
        cache: false,
        contentType: false,
        processData: false,
        dataType: 'json',
        success: function (data) {
            btn.prop('disabled', false).text('Save Changes');
            notify(data.type === 'success' ? 'Saved' : 'Error', data.message, data.type === 'success' ? 'success' : 'error');
            if (data.type === 'success') {
                $('#detailsModal').modal('hide');
                fetchAll();
            }
        },
        error: function () {
            btn.prop('disabled', false).text('Save Changes');
            notify('Error', 'Unable to save', 'error');
        }
    });
});

$('#image').on('change', function () {
    var file = this.files && this.files[0];
    if (!file) return;
    $('#remove_image').prop('checked', false);
    $('#imagePreview').attr('src', URL.createObjectURL(file));
    $('#imagePreviewWrap').removeClass('d-none');
});

fetchAll();
updateLivePreview();
</script>
@endsection
