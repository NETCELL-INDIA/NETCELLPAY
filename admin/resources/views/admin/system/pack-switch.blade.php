@extends('layouts.master')
@section('title') {{ $title }} @endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') System @endslot
@slot('title') {{ $title }} @endslot
@endcomponent
<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header align-items-center d-flex">
                <h4 class="card-title mb-0 flex-grow-1">{{ $title }}</h4>
                <button type="button" class="btn btn-info" onclick="createPack()">Create New</button>
            </div>
            <div class="card-body">
                @if($mode === 'range')
                    <p class="text-muted">From and To include both ends. 100 to 499 and 500 to 5000 do not share 500. A recharge inside a range uses that API. A recharge outside every range keeps the operator primary API, State Wise, and User Wise.</p>
                @else
                    <p class="text-muted">Exact packs only, for example 199,239,299. A matching pack uses this API before any amount range. Other amounts are unchanged.</p>
                @endif
                <div id="list_result"><h4 class="text-center text-secondary my-3">No record found</h4></div>
            </div>
        </div>
    </div>
</div>
<div id="detailsModal" class="modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">{{ $title }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="pack_form">
                @csrf
                <input type="hidden" name="edit_id" id="edit_id" value="0">
                <input type="hidden" name="mode" value="{{ $mode }}">
                <div class="modal-body">
                    <div class="row gy-3">
                        <div class="col-md-4">
                            <label class="form-label">Services</label>
                            <select class="form-select service_name" name="service_id" id="service_id" required></select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Providers</label>
                            <select class="form-select" name="provider_id" id="provider_id" required>
                                <option value="">Select Provider</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Apis</label>
                            <select class="form-select api_name" name="api_id" id="api_id" required></select>
                        </div>
                        @if($mode === 'range')
                        <div class="col-md-3">
                            <label class="form-label">From</label>
                            <input type="number" min="1" step="0.01" class="form-control" name="from_amount" id="from_amount" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">To</label>
                            <input type="number" min="1" step="0.01" class="form-control" name="to_amount" id="to_amount" required>
                        </div>
                        @else
                        <div class="col-md-6">
                            <label class="form-label">Denomination, example 199,239,299</label>
                            <input type="text" class="form-control" name="amounts" id="amounts" required>
                        </div>
                        @endif
                        <div class="col-md-3">
                            <label class="form-label">Status</label>
                            <select class="form-select" name="status" id="status" required>
                                <option value="1">Active</option>
                                <option value="0">Deactive</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary" id="pack_save">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
@section('script')
<script>
var packMode = @json($mode);
function packError(text) {
    Swal.fire({ title: 'Error', text: text, icon: 'error' });
}
function loadPackLookups() {
    $.post(@json(route('apiAndService')), { _token: '{{ csrf_token() }}' }, function (res) {
        var api = '<option value="">Select Api</option>';
        var service = '<option value="">Select Service</option>';
        $.each(res.apis || [], function (_, row) {
            api += '<option value="' + row.id + '">' + String(row.api_name || '').toUpperCase() + '</option>';
        });
        $.each(res.service || [], function (_, row) {
            service += '<option value="' + row.id + '">' + String(row.service_name || '').toUpperCase() + '</option>';
        });
        $('#api_id').html(api);
        $('#service_id').html(service);
    });
}
function loadProviders(serviceId, selected) {
    $.post(@json(route('rechargeGetProvider')), { _token: '{{ csrf_token() }}', service_id: serviceId }, function (res) {
        var html = '<option value="">Select Provider</option>';
        $.each((res && res.data) || [], function (_, row) {
            html += '<option value="' + row.id + '">' + row.provider_name + '</option>';
        });
        $('#provider_id').html(html);
        if (selected) $('#provider_id').val(String(selected));
    });
}
function loadPacks() {
    $('#list_result').html('<h4 class="text-center text-secondary my-3">Loading...</h4>');
    $.post(@json($listRoute), { _token: '{{ csrf_token() }}', page: 1, limit: 50, mode: packMode }, function (res) {
        $('#list_result').html(res);
    });
}
function createPack() {
    $('#pack_form')[0].reset();
    $('#edit_id').val(0);
    $('#service_id, #provider_id').prop('disabled', false);
    $('#detailsModal').modal('show');
}
$(document).on('change', '#service_id', function () {
    loadProviders($(this).val(), '');
});
$(document).on('click', '.editDetails', function () {
    var id = $(this).attr('id');
    $.post(@json($getRoute), { _token: '{{ csrf_token() }}', id: id, mode: packMode }, function (data) {
        if (!data || data.type !== 'success') {
            packError((data && data.message) || 'Unable to load');
            return;
        }
        var row = data.data;
        $('#edit_id').val(row.id);
        $('#service_id').val(String(row.service_id)).prop('disabled', true);
        loadProviders(row.service_id, row.provider_id);
        $('#provider_id').prop('disabled', true);
        $('#api_id').val(String(row.api_id));
        $('#status').val(String(row.status));
        if (packMode === 'range') {
            $('#from_amount').val(row.from_amount);
            $('#to_amount').val(row.to_amount);
        } else {
            $('#amounts').val(row.amounts);
        }
        $('#detailsModal').modal('show');
    });
});
$(document).on('click', '.deleteData', function () {
    var id = $(this).attr('id');
    Swal.fire({ title: 'Are you sure?', icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, delete it!' }).then(function (result) {
        if (!result.isConfirmed) return;
        $.post(@json($deleteRoute), { _token: '{{ csrf_token() }}', id: id, mode: packMode }, function (data) {
            if (data.type === 'success') {
                Swal.fire('Deleted', data.message, 'success');
                loadPacks();
            } else {
                packError(data.message || 'Unable to delete');
            }
        });
    });
});
$('#pack_form').on('submit', function (e) {
    e.preventDefault();
    var btn = $('#pack_save');
    btn.prop('disabled', true);
    $('#service_id, #provider_id').prop('disabled', false);
    $.ajax({
        url: @json($saveRoute),
        method: 'post',
        data: $(this).serialize(),
        dataType: 'json',
        success: function (data) {
            btn.prop('disabled', false);
            if (data.type === 'success') {
                $('#detailsModal').modal('hide');
                Swal.fire('Saved', data.message, 'success');
                loadPacks();
            } else {
                if ($('#edit_id').val() !== '0') $('#service_id, #provider_id').prop('disabled', true);
                packError(data.message || 'Unable to save');
            }
        },
        error: function () {
            btn.prop('disabled', false);
            packError('Unable to save');
        }
    });
});
loadPackLookups();
loadPacks();
</script>
@endsection
