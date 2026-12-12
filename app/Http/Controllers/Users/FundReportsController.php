<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Redirect;
use Validator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Session;
class FundReportsController extends Controller
{
    public function index(Request $post)
    {
        return view('users.fund.fund-report');
    }

    public function fetchAll(Request $post)
    {
        $rules = array(
            'page' => 'required|numeric',
            'limit' => 'required|numeric',
        );

        $validator = \Validator::make($post->all(), array_reverse($rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $value) {
                $error = $value[0];
            }
            return '<h4 class="text-center text-secondary my-3">'.$error.'</h4>';
        }

        if($post->from_date){
            $from_date = $post->from_date." 00:00:00";
            $to_date = $post->to_date." 23:59:59";
            if($post->tbl_type == 0){
                $table = "reports";
            }else{
                $table = "backup_reports";
            }
        }else{
            $from_date = Carbon::today()->format('Y-m-d')." 00:00:00";
            $to_date = Carbon::today()->format('Y-m-d')." 23:59:59";
            $table = "reports";
        }  

        if($post->page){
            $page = $post->page; 
        }else{
            $page = 1; 
        }

        if($post->limit){
            if($post->limit <= 50){
                $limit = $post->limit; 
            }else{
                $limit = 10;  
            }
        }else{
            $limit = 10; 
        }
        $start= ($page-1) * $limit;
        $total_row = DB::table($table)
        ->where('user_id', Session::get('user_id'))
        ->whereBetween('created_at', [$from_date,$to_date])
        ->whereIn('transaction_type',['Transfer Money','Receive Money','Upi Add Money','Self Money','Money Reverse','Reverse Money'])
        ->orderBy('id', 'DESC')->get();
        $total_row_count = $total_row->count();
        $total_pages = ceil($total_row_count / $limit);
        $page_link = '';
        for ($i1=1; $i1<=$total_pages; $i1++) {
            if($page == $i1){
                $act = "active";
                $d = "";
            }else{
                $act = "";
                $d = 'onclick="tableSearch('.$i1.')"';
            }
            $page_link .= '<li class="page-item "><a href="javascript:void(0)" class="page-link '.$act.'" '.$d.'>'.$i1.'</a></li>';
        };


        $list = DB::table($table)
        ->where('user_id', Session::get('user_id'))->whereBetween('created_at', [$from_date,$to_date])
        ->whereIn('transaction_type',['Transfer Money','Receive Money','Upi Add Money','Self Money','Money Reverse','Reverse Money'])
        ->offset($start)->limit($limit)->get();
        $list_count = $list->count();
        $output = report_opening_banner((int) Session::get('user_id'), $from_date, $to_date, $table);
		if ($list->count() > 0) {
			$output .= '<div class="table-responsive">';
            $output .= '<div class="row">
            <div class="col-sm-1">
                <select class="form-select mb-3 page_limit" aria-label="Page Limit" id="page_limit">
                    <option ' . ($limit == "5" ? "selected" : "") . ' value="5">5</option>
                    <option ' . ($limit == "10" ? "selected" : "") . ' value="10" >10</option>
                    <option ' . ($limit == "15" ? "selected" : "") . ' value="15">15</option>
                    <option ' . ($limit == "25" ? "selected" : "") . ' value="25">25</option>
                    <option ' . ($limit == "50" ? "selected" : "") . ' value="50">50</option>
                </select>
            </div>
            <div class="col-sm-9">
                </br>
            </div>
            
            <div class="col-sm-2">
                <input type="text" class="form-control" id="searchValueTable" placeholder="Enter Search Value">
            </div>
        </div><br>';
        $output .= '<table class="table table-bordered table-nowrap" id="pagination_table"><thead>
              <tr>
                <th>ID</th>
                <th>Date & Time</th>
                <th>Order Id</th>
                <th>Tr Type</th>
                <th>Credit By</th>
                <th>Debit By</th>
                <th>Remark</th>
                <th>Amount</th>
                <th>Credit/Debit</th>
                <th>Opening</th>
                <th>Closing</th>
              </tr>
            </thead>
            <tbody>';
            $i=$start + 1;
			foreach ($list as $list) {

                $credit = DB::table('users')->where('id', $list->credit_user_id)->first();
                if($credit){
                    $c_first_name = $credit->first_name;
                    $c_middle_name = $credit->middle_name;
                    $c_last_name = $credit->last_name;
                    $c_outlet_name = $credit->outlet_name;
                    $c_mobile_number = $credit->mobile_number;
                }else{
                    $c_first_name = "-";
                    $c_middle_name = "";
                    $c_last_name = "";
                    $c_outlet_name = "-";
                    $c_mobile_number = "-";
                }

                $debit = DB::table('users')->where('id', $list->debit_user_id)->first();
                if($debit){
                    $d_first_name = $debit->first_name;
                    $d_middle_name = $debit->middle_name;
                    $d_last_name = $debit->last_name;
                    $d_outlet_name = $debit->outlet_name;
                    $d_mobile_number = $debit->mobile_number;
                }else{
                    $d_first_name = "-";
                    $d_middle_name = "";
                    $d_last_name = "";
                    $d_outlet_name = "-";
                    $d_mobile_number = "-";
                }
                if($list->fund_type == "Credit"){
                    $bg = "success";
                    $inr = "green";
                }elseif ($list->fund_type == "Debit") {
                    $bg = "danger";
                    $inr = "red";
                }else{
                    $bg = "warning";
                    $inr = "black";
                }
				$output .= '<tr>
                <td>' . $i . '</td>
                <td>' . $list->transaction_date . '</td>
                <td>' . $list->order_id . '</td>
                <td>
                    <span class="badge badge-gradient-info">' . $list->transaction_type . '</span>
                </td>
                <td>
                    Name : '.$c_first_name.' '.$c_middle_name.' '.$c_last_name.' </br>
                    Outlet Name : ' . $c_outlet_name . ' </br>
                    Mobile No. : ' . $c_mobile_number . ' </br>
                </td>
                <td>
                    Name : '.$d_first_name.' '.$d_middle_name.' '.$d_last_name.' </br>
                    Outlet Name : ' . $d_outlet_name . ' </br>
                    Mobile No. : ' . $d_mobile_number . ' </br>
                </td>
                <td>' . $list->remark . '</td>
                <td style="color: '.$inr.';font-size: 18px;"> ₹ ' . $list->total_amount . '</td> 
                <td>
                    <span class="badge rounded-pill text-bg-' . $bg . '">' . $list->fund_type . '</span>
                </td>
                <td> ₹ ' . $list->opening_balance . '</td>
                <td> ₹ ' . $list->closing_balance . '</td>
              </tr>';
              $i++;
			}
			$output .= '</tbody></table>';
            $output .= '<div class="row">
                <div class="col-sm-2">
                        <span>Showing '.($start + 1).' to '.($start + $list_count).' of '.$list_count.' entries ('.$total_row_count.' entries)</span>
                </div>
                <div class="col-sm-6">
                <br>
                </div>
                <div class="col-sm-4">
                        <nav aria-label="Page navigation example">
                        <ul class="pagination">
                            <li class="page-item '.($page  == 1 || $page  == 0 ? "disabled" : "").'">
                                <a class="page-link" href="javascript:void(0)" onclick="tableSearch('.($page - 1).')">← &nbsp; Prev</a>
                            </li>
                                '.$page_link.'
                            <li class="page-item '.($page + 1 == $i1 ? "disabled" : "").'">
                                <a class="page-link" href="javascript:void(0)" onclick="tableSearch('.($page + 1 == $i1 ? $page : $page + 1).')">Next &nbsp; →</a>
                            </li>
                        </ul>
                    </nav>
                </div>
            </div><br>';

            $output .= '</div>';
			echo $output;
		} else {
			echo '<h4 class="text-center text-secondary my-3">No record found</h4>';
		}
        
    }

    public function download(Request $post)
    {
        $user = DB::table('users')->where('id', Session::get('user_id'))->whereNotIn('role_id', [1, 2])->first();
        abort_unless($user, 403);

        $today = Carbon::today()->format('Y-m-d');
        $from = (string) $post->get('from_date');
        $to = (string) $post->get('to_date');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = $today;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $from;
        }
        $table = ((string) $post->get('tbl_type') === '1' && \Illuminate\Support\Facades\Schema::hasTable('backup_reports'))
            ? 'backup_reports'
            : 'reports';

        $rows = DB::table($table)
            ->where('user_id', $user->id)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->whereIn('transaction_type', ['Transfer Money', 'Receive Money', 'Upi Add Money', 'Self Money', 'Money Reverse', 'Reverse Money'])
            ->orderByDesc('id')
            ->limit(4000)
            ->get([
                'created_at', 'order_id', 'transaction_type', 'fund_type',
                'total_amount', 'opening_balance', 'closing_balance', 'remark',
            ]);

        $period = report_period_balances((int) $user->id, $from.' 00:00:00', $to.' 23:59:59', $table);
        $csv = "opening_balance,".number_format($period['opening'], 2, '.', '')."\n";
        $csv .= "closing_balance,".number_format($period['closing'], 2, '.', '')."\n";
        $csv .= "date,order_id,type,credit_debit,amount,opening,closing,remark\n";
        foreach ($rows as $row) {
            $line = [
                (string) $row->created_at,
                (string) $row->order_id,
                (string) $row->transaction_type,
                (string) $row->fund_type,
                (string) $row->total_amount,
                (string) $row->opening_balance,
                (string) $row->closing_balance,
                (string) $row->remark,
            ];
            $csv .= implode(',', array_map(function ($value) {
                $value = str_replace(["\r", "\n"], ' ', $value);
                if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
                    $value = "'".$value;
                }

                return '"'.str_replace('"', '""', $value).'"';
            }, $line))."\n";
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="fund-report-'.$from.'-to-'.$to.'.csv"',
        ]);
    }

}
