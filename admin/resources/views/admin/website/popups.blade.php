@extends('layouts.master')
@section('title') Popup Master @endsection
@section('css')
<style>
.np-popup-hero{display:flex;justify-content:space-between;gap:16px;align-items:flex-start;flex-wrap:wrap;margin-bottom:16px}
.np-popup-hero h4{margin:0 0 4px;color:#16356e}
.np-popup-hero p{margin:0;color:#5c6b7a;max-width:640px}
.np-live-card{border:1px solid #e6ebf2;border-radius:14px;padding:14px 16px;background:#fff;height:100%}
.np-live-card span{display:block;font-size:12px;color:#6b7785;text-transform:uppercase;letter-spacing:.04em}
.np-live-card strong{display:block;margin-top:4px;color:#16356e;font-size:16px}
.np-popup-toolbar{display:flex;gap:10px;flex-wrap:wrap;margin:16px 0}
.np-popup-toolbar .form-control,.np-popup-toolbar .form-select{max-width:220px}
.np-popup-table img{height:54px;width:88px;object-fit:cover;border-radius:8px;background:#f4f7fb}
.np-popup-actions{display:flex;gap:6px;flex-wrap:wrap}
.np-audience{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.np-audience label{border:1px solid #d9e1ec;border-radius:12px;padding:12px;cursor:pointer;margin:0;background:#fff}
.np-audience input{margin-right:6px}
.np-audience label.is-on{border-color:#16356e;background:#f3f7ff;box-shadow:0 0 0 1px #16356e}
.np-audience small{display:block;color:#6b7785;margin-top:4px}
.np-preview-mask{position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:2000;display:none;align-items:center;justify-content:center;padding:16px}
.np-preview-mask.is-open{display:flex}
.np-preview-card{background:#fff;border-radius:16px;max-width:420px;width:100%;overflow:hidden;position:relative}
.np-preview-card img{display:block;width:100%;max-height:320px;object-fit:contain;background:#f8fafc}
.np-preview-copy{padding:16px 18px 18px}
.np-preview-close{position:absolute;top:8px;right:10px;border:0;background:#fff;border-radius:50%;width:32px;height:32px;font-size:22px;line-height:32px}
.np-preview-btn{display:inline-block;margin-top:12px;background:#16356e;color:#fff;border-radius:8px;padding:8px 14px;text-decoration:none}
.np-state-live{background:#0ab39c}
.np-state-scheduled{background:#299cdb}
.np-state-expired{background:#f7b84b;color:#212529}
.np-state-inactive{background:#878a99}
@media (max-width:767px){.np-audience{grid-template-columns:1fr}.np-popup-toolbar .form-control,.np-popup-toolbar .form-select{max-width:100%}}
</style>
@endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Website @endslot
@slot('title') Popup Master @endslot
@endcomponent

<div class="np-popup-hero">
    <div>
        <h4>Popup Master</h4>
        <p>Send an image, a message, or both. Choose Website, Mobile App, or both. The first live popup in sort order is the one customers see.</p>
    </div>
    <button type="button" class="btn btn-primary" onclick="openCreate()">Create Popup</button>
</div>

<div class="row g-3" id="live_cards">
    <div class="col-md-4"><div class="np-live-card"><span>Website now</span><strong id="live_website">Loading...</strong></div></div>
    <div class="col-md-4"><div class="np-live-card"><span>Mobile App now</span><strong id="live_app">Loading...</strong></div></div>
    <div class="col-md-4"><div class="np-live-card"><span>Active popups</span><strong id="live_count">0</strong></div></div>
</div>

<div class="card mt-3">
    <div class="card-body">
        <div class="np-popup-toolbar">
            <input type="search" class="form-control" id="popup_search" placeholder="Search title or message">
            <select class="form-select" id="popup_audience">
                <option value="">All places</option>
                <option value="website">Website</option>
                <option value="app">Mobile App</option>
                <option value="both">Website and App</option>
            </select>
            <select class="form-select" id="popup_state">
                <option value="">All status</option>
                <option value="live">Live now</option>
                <option value="scheduled">Scheduled</option>
                <option value="expired">Expired</option>
                <option value="inactive">Inactive</option>
            </select>
        </div>
        <div class="table-responsive">
            <table class="table table-bordered align-middle np-popup-table mb-0">
                <thead>
                    <tr>
                        <th>Popup</th>
                        <th>Send to</th>
                        <th>Schedule</th>
                        <th>Show</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="popup_rows">
                    <tr><td colspan="6" class="text-center text-secondary">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div id="popupModal" class="modal fade" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <form id="popup_form" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="edit_id" id="edit_id" value="0">
                <input type="hidden" name="remove_image" id="remove_image" value="0">
                <div class="modal-header">
                    <h5 class="modal-title" id="popupModalLabel">Create Popup</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Send to</label>
                        <div class="np-audience">
                            <label><input type="radio" name="audience" value="website"> Website<small>Public website and retailer portal</small></label>
                            <label><input type="radio" name="audience" value="app"> Mobile App<small>Retailer Android app</small></label>
                            <label><input type="radio" name="audience" value="both" checked> Both<small>Website and Mobile App</small></label>
                        </div>
                    </div>
                    <div class="row gy-3">
                        <div class="col-md-8">
                            <label class="form-label">Title</label>
                            <input type="text" class="form-control" name="title" id="title" required maxlength="190">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Status</label>
                            <select class="form-select" name="status" id="status">
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Image</label>
                            <input type="file" class="form-control" name="image" id="image" accept="image/jpeg,image/png,image/webp,image/gif">
                            <div class="form-text">Image or message is enough. JPG, PNG, WEBP, GIF up to 4 MB.</div>
                            <div id="image_keep" class="mt-2" style="display:none">
                                <img id="image_keep_preview" alt="" style="height:64px;border-radius:8px">
                                <button type="button" class="btn btn-sm btn-outline-danger ms-2" onclick="removeCurrentImage()">Remove image</button>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Show</label>
                            <select class="form-select" name="show_mode" id="show_mode">
                                <option value="session">Once in this visit</option>
                                <option value="daily">Once a day</option>
                                <option value="always">Every time the page opens</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Message</label>
                            <textarea class="form-control" name="body" id="body" rows="4" maxlength="2000" placeholder="Write the message customers should read"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Link URL</label>
                            <input type="text" class="form-control" name="link_url" id="link_url" placeholder="https:// or /users/...">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Button text</label>
                            <input type="text" class="form-control" name="button_text" id="button_text" maxlength="80" placeholder="Open offer">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Start</label>
                            <input type="datetime-local" class="form-control" name="starts_at" id="starts_at">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">End</label>
                            <input type="datetime-local" class="form-control" name="ends_at" id="ends_at">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Sort</label>
                            <input type="number" class="form-control" name="sort_order" id="sort_order" value="0">
                            <div class="form-text">Smaller number shows first.</div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" onclick="previewForm()">View</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary" id="popup_save_btn">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="np-preview-mask" id="popupPreview">
    <div class="np-preview-card">
        <button type="button" class="np-preview-close" onclick="closePreview()">&times;</button>
        <img id="preview_image" alt="" style="display:none">
        <div class="np-preview-copy">
            <strong id="preview_title"></strong>
            <p id="preview_message" style="white-space:pre-wrap;margin:8px 0 0"></p>
            <a href="#" class="np-preview-btn" id="preview_button" style="display:none" target="_blank" rel="noopener"></a>
            <div class="text-muted mt-2" id="preview_meta"></div>
        </div>
    </div>
</div>
@endsection
@section('script')
<script>
var popupRows = [];
var keptImageUrl = '';
var token = '{{ csrf_token() }}';

function note(title, text, icon) {
    Swal.fire({ title: title, text: text, icon: icon });
}
function audienceLabel(value) {
    if (value === 'website') return 'Website';
    if (value === 'app') return 'Mobile App';
    return 'Website and App';
}
function showLabel(value) {
    if (value === 'daily') return 'Once a day';
    if (value === 'always') return 'Every visit';
    return 'Once in this visit';
}
function stateBadge(state) {
    var label = { live: 'Live now', scheduled: 'Scheduled', expired: 'Expired', inactive: 'Inactive' }[state] || state;
    return '<span class="badge np-state-' + state + '">' + label + '</span>';
}
function markAudience() {
    $('.np-audience label').removeClass('is-on');
    $('.np-audience input:checked').closest('label').addClass('is-on');
}
function loadPopups() {
    $.post('{{ route('websitePopupList') }}', { _token: token }, function (res) {
        if (res.type !== 'success') {
            $('#popup_rows').html('<tr><td colspan="6" class="text-center text-danger">' + (res.message || 'Unable to load') + '</td></tr>');
            return;
        }
        popupRows = res.rows || [];
        $('#live_website').text(res.live && res.live.website ? res.live.website.title : 'No popup');
        $('#live_app').text(res.live && res.live.app ? res.live.app.title : 'No popup');
        $('#live_count').text(popupRows.filter(function (row) { return row.status === 1; }).length);
        renderRows();
    }).fail(function () {
        $('#popup_rows').html('<tr><td colspan="6" class="text-center text-danger">Unable to load popups</td></tr>');
    });
}
function renderRows() {
    var q = ($('#popup_search').val() || '').toLowerCase();
    var audience = $('#popup_audience').val();
    var state = $('#popup_state').val();
    var rows = popupRows.filter(function (row) {
        var hay = ((row.title || '') + ' ' + (row.body || '')).toLowerCase();
        if (q && hay.indexOf(q) === -1) return false;
        if (audience && row.audience !== audience) return false;
        if (state && row.state !== state) return false;
        return true;
    });
    if (!rows.length) {
        $('#popup_rows').html('<tr><td colspan="6" class="text-center text-secondary">No popup found</td></tr>');
        return;
    }
    var html = '';
    rows.forEach(function (row) {
        var thumb = row.image_url
            ? '<img src="' + row.image_url + '" alt="">'
            : '<span class="badge bg-light text-dark">Message</span>';
        var schedule = (row.starts_at || 'Now') + ' → ' + (row.ends_at || 'No end');
        html += '<tr>'
            + '<td><div class="d-flex gap-2 align-items-center">' + thumb + '<div><strong>' + $('<div>').text(row.title).html() + '</strong><div class="text-muted small">' + $('<div>').text(row.body || 'Image popup').html() + '</div></div></div></td>'
            + '<td>' + audienceLabel(row.audience) + '</td>'
            + '<td class="small">' + schedule.replace('T', ' ') + '</td>'
            + '<td>' + showLabel(row.show_mode) + '</td>'
            + '<td>' + stateBadge(row.state) + '<div class="form-check form-switch mt-1"><input class="form-check-input popup-toggle" type="checkbox" data-id="' + row.id + '"' + (row.status === 1 ? ' checked' : '') + '></div></td>'
            + '<td><div class="np-popup-actions">'
            + '<button type="button" class="btn btn-sm btn-info popup-view" data-id="' + row.id + '">View</button>'
            + '<button type="button" class="btn btn-sm btn-primary popup-edit" data-id="' + row.id + '">Edit</button>'
            + '<button type="button" class="btn btn-sm btn-secondary popup-copy" data-id="' + row.id + '">Copy</button>'
            + '<button type="button" class="btn btn-sm btn-danger popup-delete" data-id="' + row.id + '">Delete</button>'
            + '</div></td></tr>';
    });
    $('#popup_rows').html(html);
}
function resetForm() {
    $('#popup_form')[0].reset();
    $('#edit_id').val(0);
    $('#remove_image').val(0);
    $('#sort_order').val(0);
    $('#image_keep').hide();
    keptImageUrl = '';
    $('input[name=audience][value=both]').prop('checked', true);
    markAudience();
}
function openCreate() {
    resetForm();
    $('#popupModalLabel').text('Create Popup');
    $('#popupModal').modal('show');
}
function fillForm(row) {
    resetForm();
    $('#edit_id').val(row.id);
    $('#title').val(row.title);
    $('#body').val(row.body);
    $('#link_url').val(row.link_url);
    $('#button_text').val(row.button_text);
    $('#sort_order').val(row.sort_order);
    $('#status').val(String(row.status));
    $('#show_mode').val(row.show_mode);
    $('#starts_at').val(row.starts_at);
    $('#ends_at').val(row.ends_at);
    $('input[name=audience][value="' + row.audience + '"]').prop('checked', true);
    markAudience();
    if (row.image_url) {
        keptImageUrl = row.image_url;
        $('#image_keep_preview').attr('src', row.image_url);
        $('#image_keep').show();
    }
}
function removeCurrentImage() {
    $('#remove_image').val(1);
    keptImageUrl = '';
    $('#image_keep').hide();
}
function previewData(data) {
    if (data.image_url) {
        $('#preview_image').attr('src', data.image_url).show();
    } else {
        $('#preview_image').hide();
    }
    $('#preview_title').text(data.title || '');
    $('#preview_message').text(data.body || '');
    if (data.link_url && data.button_text) {
        $('#preview_button').attr('href', data.link_url).text(data.button_text).show();
    } else {
        $('#preview_button').hide();
    }
    $('#preview_meta').text(audienceLabel(data.audience) + ' · ' + showLabel(data.show_mode));
    $('#popupPreview').addClass('is-open');
}
function previewForm() {
    var file = $('#image')[0].files[0];
    var data = {
        title: $('#title').val(),
        body: $('#body').val(),
        link_url: $('#link_url').val(),
        button_text: $('#button_text').val(),
        audience: $('input[name=audience]:checked').val(),
        show_mode: $('#show_mode').val(),
        image_url: keptImageUrl
    };
    if (file) {
        data.image_url = URL.createObjectURL(file);
    }
    previewData(data);
}
function closePreview() {
    $('#popupPreview').removeClass('is-open');
}
function findRow(id) {
    return popupRows.find(function (row) { return String(row.id) === String(id); });
}

$(function () {
    loadPopups();
    markAudience();
    $('#popup_search, #popup_audience, #popup_state').on('input change', renderRows);
    $(document).on('change', '.np-audience input', markAudience);
    $(document).on('click', '.popup-view', function () {
        var row = findRow($(this).data('id'));
        if (row) previewData(row);
    });
    $(document).on('click', '.popup-edit', function () {
        var row = findRow($(this).data('id'));
        if (!row) return;
        fillForm(row);
        $('#popupModalLabel').text('Edit Popup');
        $('#popupModal').modal('show');
    });
    $(document).on('click', '.popup-copy', function () {
        var id = $(this).data('id');
        $.post('{{ route('websitePopupDuplicate') }}', { id: id, _token: token }, function (res) {
            note(res.type, res.message, res.type);
            if (res.type === 'success') loadPopups();
        });
    });
    $(document).on('click', '.popup-delete', function () {
        var id = $(this).data('id');
        Swal.fire({ title: 'Delete this popup?', icon: 'warning', showCancelButton: true, confirmButtonText: 'Delete' }).then(function (r) {
            if (!r.isConfirmed) return;
            $.post('{{ route('websitePopupDelete') }}', { id: id, _token: token }, function (res) {
                note(res.type, res.message, res.type);
                if (res.type === 'success') loadPopups();
            });
        });
    });
    $(document).on('change', '.popup-toggle', function () {
        var box = this;
        $.post('{{ route('websitePopupToggle') }}', { id: $(box).data('id'), _token: token }, function (res) {
            note(res.type, res.message, res.type);
            loadPopups();
        }).fail(function () {
            box.checked = !box.checked;
            note('error', 'Unable to change status.', 'error');
        });
    });
    $('#popup_form').on('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(this);
        $('#popup_save_btn').prop('disabled', true).text('Saving...');
        $.ajax({
            url: '{{ route('websitePopupSave') }}',
            method: 'post',
            data: fd,
            processData: false,
            contentType: false,
            success: function (res) {
                $('#popup_save_btn').prop('disabled', false).text('Save');
                note(res.type, res.message, res.type);
                if (res.type === 'success') {
                    $('#popupModal').modal('hide');
                    loadPopups();
                }
            },
            error: function () {
                $('#popup_save_btn').prop('disabled', false).text('Save');
                note('error', 'Unable to save.', 'error');
            }
        });
    });
    $('#popupPreview').on('click', function (e) {
        if (e.target === this) closePreview();
    });
});
</script>
@endsection
