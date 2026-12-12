@extends('layouts.master')
@section('title') Complaints @endsection
@section('css')
<!--datatable css-->
<link href="https://cdn.datatables.net/1.11.5/css/dataTables.bootstrap5.min.css" rel="stylesheet" type="text/css" />
<!--datatable responsive css-->
<link href="https://cdn.datatables.net/responsive/2.2.9/css/responsive.bootstrap.min.css" rel="stylesheet" type="text/css" />
<link href="https://cdn.datatables.net/buttons/2.2.2/css/buttons.dataTables.min.css" rel="stylesheet" type="text/css" />
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
@endsection
@section('content')
@component('components.breadcrumb')
@slot('li_1') Support @endslot
@slot('title')Complaints @endslot
@endcomponent

<div class="complaint-page">
<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header"><h4 class="card-title mb-0">Create Support Ticket</h4></div>
            <div class="card-body">
                <p class="text-muted">This creates a ticket only. It does not refund, debit, or send a second recharge. A successful recharge complaint stays on the recharge screen.</p>
                <div class="row gy-3">
                    <div class="col-lg-4">
                        <label class="form-label">Type</label>
                        <select class="form-select" id="ticket_kind">
                            <option value="pending_recharge">Pending Recharge Complaint</option>
                            <option value="refund">Refund Complaint</option>
                            <option value="dispute">Transaction Dispute</option>
                            <option value="api_support">API Technical Support</option>
                        </select>
                    </div>
                    <div class="col-lg-4" id="ticket_report_wrap">
                        <label class="form-label">Transaction ID</label>
                        <input type="text" class="form-control" id="ticket_report_id" inputmode="numeric" placeholder="Report ID from the transaction">
                    </div>
                    <div class="col-lg-12">
                        <label class="form-label">Message</label>
                        <textarea class="form-control" id="ticket_message" maxlength="1000" rows="3"></textarea>
                    </div>
                    <div class="col-lg-3">
                        <button type="button" class="btn btn-primary" id="ticket_submit_btn" onclick="submitSupportTicket()">Create ticket</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header align-items-center d-flex">
                <h4 class="card-title mb-0 flex-grow-1">Filter</h4>
                <div class="flex-shrink-0">
                </div>
            </div>
            <div class="card-body">
                <form action="#">
                    <div class="row gy-3">
                        
                        <div class="col-lg-5">
                            <div>
                                <label class="form-label mb-0">From Date</label>
                                <input type="date" class="form-control" name="from_date" value="" id="from_date">
                            </div>
                        </div>
                        <div class="col-lg-5">
                            <div>
                                <label class="form-label mb-0">To Date </label>
                                <input type="date" class="form-control" name="to_date" value="" id="to_date">
                            </div>  
                        </div>
                        <div class="col-lg-2">
                            <div>
                                <label class="form-label mb-0"></label>
                                <button type="button" id="search_btn" class="form-control btn btn-secondary bg-gradient waves-effect waves-light" onclick="fetchAllSearch()">Search</button>
                            </div>  
                        </div>
                    </div>                          
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header align-items-center d-flex">
                <h4 class="card-title mb-0 flex-grow-1">Complaint List</h4>
                <div class="flex-shrink-0">
                </div>
            </div>
            <div class="card-body" id="list_result">
                <h4 class="text-center text-secondary my-3">No records found</h4>
            </div>
        </div>
    </div>
</div>
</div>


<!-- Report Modals -->
<div id="reportModal" class="modal" tabindex="-1" aria-labelledby="reportModalLabel" data-bs-backdrop="static"
    data-bs-keyboard="false" aria-hidden="true" style="display: none;">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Transaction Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"> </button>
            </div>
            <div class="modal-body" id="report_result">
                
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <!-- <button type="submit" class="btn btn-primary" id="complaint_now_btn" onclick="complaintSubmit()">Submit</button> -->
            </div>
        </div><!-- /.modal-content -->
    </div><!-- /.modal-dialog -->
</div><!-- /.modal -->

<div id="ticketChatModal" class="modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ticket_chat_title">Support Chat</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="ticket_chat_status" class="mb-2"></div>
                <div id="ticket_chat_messages" style="max-height:280px;overflow:auto"></div>
                <textarea class="form-control mt-2" id="ticket_chat_body" maxlength="1000" rows="2" placeholder="Reply"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" onclick="sendTicketReply()">Send</button>
            </div>
        </div>
    </div>
</div>

@endsection
@section('script')
<script>
    fetchAll(1,50);
    var openChatId = 0;
    $('#ticket_kind').on('change', function() {
        $('#ticket_report_wrap').toggle($(this).val() !== 'api_support');
    });
    function submitSupportTicket() {
        $('#ticket_submit_btn').prop('disabled', true);
        $.ajax({
            url: '{{ route('supportTicketStore') }}',
            method: 'post',
            dataType: 'json',
            data: {
                kind: $('#ticket_kind').val(),
                report_id: $('#ticket_report_id').val(),
                message: $('#ticket_message').val(),
                _token: '{{ csrf_token() }}'
            },
            success: function(res) {
                $('#ticket_submit_btn').prop('disabled', false);
                if (res.type === 'success') {
                    $('#ticket_message').val('');
                    fetchAll(1, 50);
                }
                alert(res.message || 'Unable to create the ticket.');
            },
            error: function() {
                $('#ticket_submit_btn').prop('disabled', false);
                alert('Unable to create the ticket.');
            }
        });
    }
    function openTicketChat(id) {
        openChatId = id;
        $.ajax({
            url: '{{ route('supportTicketThread') }}',
            method: 'post',
            dataType: 'json',
            data: {complaint_id: id, _token: '{{ csrf_token() }}'},
            success: function(res) {
                if (res.type !== 'success') {
                    alert(res.message || 'Ticket not found.');
                    return;
                }
                $('#ticket_chat_title').text(res.request_id + ' - ' + res.status);
                $('#ticket_chat_status').text('Ticket status: ' + res.status);
                var html = '';
                $.each(res.messages || [], function(_, row) {
                    html += '<div class="border rounded p-2 mb-2"><strong>' + $('<div>').text(row.sender_role || '').html() + '</strong><div>' + $('<div>').text(row.body || '').html() + '</div></div>';
                });
                $('#ticket_chat_messages').html(html || '<div class="text-muted">No messages.</div>');
                $('#ticketChatModal').modal('show');
            }
        });
    }
    function sendTicketReply() {
        if (!openChatId) return;
        $.ajax({
            url: '{{ route('supportTicketReply') }}',
            method: 'post',
            dataType: 'json',
            data: {complaint_id: openChatId, message: $('#ticket_chat_body').val(), _token: '{{ csrf_token() }}'},
            success: function(res) {
                if (res.type === 'success') {
                    $('#ticket_chat_body').val('');
                    openTicketChat(openChatId);
                } else {
                    alert(res.message || 'Reply was not saved.');
                }
            }
        });
    }
    function fetchAllSearch() {
        var from_date = $("#from_date").val();
        var to_date = $("#to_date").val();
        var tbl_type = 0;
        $("#search_btn").text('Loading...');
        $('#search_btn').prop('disabled', true);
        $.ajax({
            url: '{{ route('ComplaintsList') }}',
            method: 'post',
            data: {
                from_date : from_date,
                to_date : to_date,
                page : 1,
                limit : 50,
                tbl_type : tbl_type,
                _token: '{{csrf_token()}}',
            },
            success: function(res) {
                $("#search_btn").text('Search');
                $('#search_btn').prop('disabled', false);
                $("#list_result").html(res);
                // var table = new DataTable('#scroll-vertical', {
                //     "scrollY": "250px",
                //     "scrollCollapse": true,
                //     "paging": false
                // });
                // $('#example').DataTable({
                //     order: [0, 'desc']
                // });
            }
        });
    }

    function reportsView(id){
        //alert(id);
        $.ajax({
            url: '{{ route('ComplaintsGetReport') }}',
            method: 'post',
            data: {_token: '{{csrf_token()}}', id},
            success: function(res) {
                //console.log(res);
                $("#report_result").html(res);
                $('#reportModal').modal('show');
            }
        });
    }

    $(document).on('change','#page_limit',function(){
        page = 1;
        limit = $('#page_limit').val();
        fetchAll(page,limit);
    });

    $(document).on('keyup','#searchValueTable',function(){
        var value = $( this ).val();
        if (this.value.length < 1) {
            $("#pagination_table tr").css("display", "");
        } else {
            $("#pagination_table tbody tr:not(:contains('"+this.value+"'))").css("display", "none");
            $("#pagination_table tbody tr:contains('"+this.value+"')").css("display", "");
        }
        //console.log(search);
    });
    function tableSearch(page) {
        limit = $('#page_limit').val();
        page = page;
        fetchAll(page,limit);
    }

    function fetchAll(page,limit) {
        var from_date = $("#from_date").val();
        var to_date = $("#to_date").val();
        // var order_id = $("#order_id").val();
        // var fund_type = $("#fund_type").val();
        // var tr_type = $("#tr_type").val();
        var tbl_type = 0;
        $("#list_result").html('<h4 class="text-center text-secondary my-3">Loading...</h4>');
        $.ajax({
            url: '{{ route('ComplaintsList') }}',
            method: 'post',
            data: {_token: '{{csrf_token()}}',from_date,tbl_type,to_date,page,limit},
            success: function(res) {
                $("#list_result").html(res);
                // var table = new DataTable('#scroll-vertical', {
                //     "scrollY": "250px",
                //     "scrollCollapse": true,
                //     "paging": false
                // });
                // $('#example').DataTable({
                //     order: [0, 'desc']
                // });
            }
        });
    }
</script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js" integrity="sha256-/xUj+3OJU5yExlq6GSYGSHk7tPXikynS7ogEvDej/m4=" crossorigin="anonymous"></script>

<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.2.9/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.2.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.2.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.2.2/js/buttons.html5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.1.3/jszip.min.js"></script>

{{-- <script src="{{ URL::asset('assets/js/pages/datatables.init.js') }}"></script> --}}


<script src="{{ URL::asset('/assets/js/app.min.js') }}"></script>

<!--jquery cdn-->
<script src="https://code.jquery.com/jquery-3.6.0.min.js" integrity="sha256-/xUj+3OJU5yExlq6GSYGSHk7tPXikynS7ogEvDej/m4=" crossorigin="anonymous"></script>
<!--select2 cdn-->
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="{{ URL::asset('/assets/js/pages/select2.init.js') }}">

@endsection
