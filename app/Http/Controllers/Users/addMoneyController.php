<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Redirect;
use Validator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use DateTime;
use Session;
use Log;
class addMoneyController extends Controller
{
    public function addMoneyRequestSubmit(Request $post)
    {
        // App UTR confirm uses this same live route (save-payment-request is not on prod yet).
        $utr = trim((string) (
            $post->input('utr_number')
            ?: $post->input('transaction_number')
            ?: $post->input('txn_id')
            ?: $post->input('reference_no')
            ?: ''
        ));
        if ($utr !== '') {
            return $this->saveUtrForAdminApproval($post, $utr);
        }

        $stopped = \App\Services\SystemSettingService::blockedMessage();
        if ($stopped) {
            return response()->json(['type' => 'error', 'message' => $stopped]);
        }
        if (isset($post->login_key)) {
            $user = DB::table('users')->where('login_key', $post->login_key)->where('id', $post->user_id)->first();
        } else {
            $user = DB::table('users')->where('id', Session::get('user_id'))->first();
        }
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.']);
        }
        if (\App\Services\Youpi\YoupiClient::configured()) {
            $checkout = app(\App\Services\Youpi\YoupiPaymentService::class)->appCheckout($user, $post->input('amount'));

            return response()->json($checkout['body'], $checkout['http']);
        }
        $company = $this->gatewayCompany();
        $upiId = \helpers::upiVpa($company ? (string) ($company->payment_gateway_key ?? '') : '');
        if (! $company || (int) ($company->payment_gateway ?? 0) !== 1 || $upiId === '') {
            return response()->json(['type' => 'error', 'message' => 'UPI payment is off. Set a UPI ID in Payment Gateway settings.']);
        }

        $minimum = (float) ($company->payment_gateway_min ?? 1);
        $maximum = (float) ($company->payment_gateway_max ?? 0);
        $amount = (float) $post->input('amount');
        if ($amount < $minimum || ($maximum > 0 && $amount > $maximum)) {
            return response()->json(['type' => 'error', 'message' => 'Amount must be between '.$minimum.' and '.$maximum.'.']);
        }

        $orderId = 'PG'.date('YmdHis').rand(11111, 999999);
        DB::table('fund_requests')->insert([
            'user_id' => $user->id,
            'request_to' => 1,
            'bank_id' => 1,
            'amount' => $amount,
            'request_date' => Carbon::now(),
            'status' => 'Pending',
            'transfer_mode' => 'UPI',
            'transaction_number' => '',
            'remark' => 'Pay to '.$upiId,
            'slip_image' => 'slip_image.png',
            'order_id' => $orderId,
            'upi' => 1,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $upiUrl = $this->upiIntentUrl($upiId, $amount, $orderId);

        return response()->json([
            'type' => 'success',
            'message' => 'Pay '.$amount.' to '.$upiId,
            'pay_url' => url('pay/upi/'.$orderId),
            'upi_url' => $upiUrl,
            'upi_id' => $upiId,
            'order_id' => $orderId,
        ]);
    }

    public function upiPayPage(string $order_id)
    {
        if (! preg_match('/^(?:PG|QR)[0-9]{12,30}$/', $order_id)) {
            abort(404);
        }
        // Instant UPI uses upi=1; QR add-money uses upi=2 — both share this pay page.
        $row = DB::table('fund_requests')->where('order_id', $order_id)->whereIn('upi', [1, 2])->first();
        $company = $this->gatewayCompany();
        $upiId = \helpers::upiVpa($company ? (string) ($company->payment_gateway_key ?? '') : '');
        if (! $row || ! $company || $upiId === '') {
            abort(404);
        }
        $amount = number_format((float) $row->amount, 2, '.', '');
        $upiUrl = $this->upiIntentUrl($upiId, (float) $amount, $order_id);

        return response()->view('users.fund.upi-pay', [
            'amount' => $amount,
            'upiId' => $upiId,
            'upiUrl' => $upiUrl,
            'orderId' => $order_id,
        ]);
    }

    private function upiIntentUrl(string $upiId, float $amount, string $orderId): string
    {
        return 'upi://pay?pa='.rawurlencode($upiId)
            .'&pn='.rawurlencode('NETCELL PAY')
            .'&am='.rawurlencode(number_format($amount, 2, '.', ''))
            .'&cu=INR&tn='.rawurlencode('Add Money '.$orderId);
    }

    public function AddMoneyStatus(Request $post,$order_id)
    {  

        $lookupId = trim((string) ($order_id !== '' ? $order_id : $post->input('order_id')));
        if($lookupId !== ''){
            $report = \Illuminate\Support\Facades\Schema::hasTable('fund_requests')
                ? DB::table('fund_requests')->where('order_id', $lookupId)->first()
                : null;
            if($report){
                if($report->status == "Transferred"){
                    try {
                        \App\Services\BillingDocumentService::issueForTransferredFund((int) $report->id);
                    } catch (\Throwable $e) {
                    }
                    $data = \App\Services\BillingDocumentService::statusPayload($report);
                    $data['status'] = "Success";
                    $data['type'] = 'success';
                    $data['message'] =  "Payment successful. Wallet has been credited.";
                    return response()->json($data);
                }else if($report->status == "Rejected"){
                    $data['status'] = "Failed";
                    $data['type'] = 'success';
                    $data['message'] =  "transaction is failed.";
                    return response()->json($data);
                }else if($report->status == "Pending"){
                    $data['status'] = "Pending";
                    $data['type'] = 'success';
                    $data['message'] =  "Waiting for the payment company to confirm this payment.";
                    return response()->json($data);
                }else{
                    return response()->json(array(
                        'type' => 'error',  
                        'message' => "status not found."
                    ));
                }    
            }else{
                $youpiStatus = app(\App\Services\Youpi\YoupiPaymentService::class)->appOrderStatus($lookupId);
                if ($youpiStatus !== null) {
                    return response()->json($youpiStatus);
                }

                return response()->json(array(
                    'type' => 'error',  
                    'message' => "record not found."
                ));
            }
        }else{
            return response()->json(array(
                'type' => 'error',  
                'message' => "order id not found."
            ));
        }
    }

    public function AddMoneyCheckStatus(Request $post,$order_id)
    {
        $data['order_id'] = $order_id;
        return view("users.fund.check-status", $data);
    }

    public function AddMoneyCallback(Request $post)
    {

//      'order_id' => 'IPU20240529213438892403',
//      'status' => 'SUCCESS',
//      'gateway_txn' => '6657521674662',
//      'remark1' => 'IPU20240529213438892403',
        // Log::info($post->all());
        // Log::info(file_get_contents("php://input"));
       // echo "<pre>";print_r($post->all());die;

       if($post->ip() !="164.52.218.75"){
            Log::warning('UPI add-money callback rejected', [
                'ip' => $post->ip(),
                'order' => $this->callbackValue($post, ['orderId', 'order_id', 'remark1']),
            ]);
            return response()->json(array(
                'type' => 'error',  
                'message' => "please point ip address."
            ));
       }
        $orderId = $this->callbackValue($post, ['orderId', 'order_id', 'remark1']);
        $status = strtolower($this->callbackValue($post, ['status']));
        $utr = $this->callbackValue($post, ['utr', 'UTR', 'gateway_txn', 'txn_id']);
        if($orderId !== ''){
            $report = DB::table('fund_requests')->where('order_id', $orderId)->where('status', 'Pending')->where('upi', 1)->first();
            if($report){
                if(in_array($status, ['success', 'successful', 'captured', 'paid', 'completed'], true)){
                    DB::beginTransaction();
                    try {
                        ///Report by first reciver by
                        $user = DB::table('users')->where('id', $report->user_id)->first();     
                        DB::table('reports')->insert([
                            'user_id' => $user->id,
                            'credit_user_id' => 1,
                            'debit_user_id' => 0,
                            'amount' => $report->amount,
                            'total_amount' => $report->amount,
                            'fund_type' => "Credit",
                            'transaction_type' => "Upi Add Money",
                            'remark' => "upi add money sucessfuly",
                            'order_id' => $report->order_id,
                            'status' => "Success",
                            'opening_balance' => $user->wallet_balance,
                            'closing_balance' => $user->wallet_balance + $report->amount,
                            'transaction_date' => Carbon::now().":".rand(111,999),
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now()
                        ]);
                        $user_data = DB::table('users')->where('id', $user->id)->first(['id','first_name','mobile_number']);
                        $user = DB::table('users')->where('id', $user->id)->update(['wallet_balance' => $user->wallet_balance + $report->amount]);
                        $CURRENT_BALANCE = DB::table('users')->where('id', $user_data->id)->first();
                        
                        
                        //////Send Sms By Cron Job Start
                        $slug = 'fund_receive';
                        $type = 'Credit';
                        $sms_tmp = DB::table('sms_templates')->where('slug', $slug)->first(['template_id','content','status']);
                        $content = $sms_tmp->content;
                        $content = str_replace('{NAME}', '' . $user_data->first_name . '', $content);
                        $content = str_replace('{TYPE}', '' . $type . '', $content);
                        $content = str_replace('{AMOUNT}', '' . $report->amount . '', $content);
                        $content = str_replace('{BY}', 'Payment Gateway', $content);
                        $content = str_replace('{CURRENT_BALANCE}', '' . $CURRENT_BALANCE->wallet_balance . '', $content);
                        \helpers::sendQueuedWhatsapp($slug, $user_data->id, (string) $user_data->mobile_number, $content, $sms_tmp);
                        //////Send Sms By Cron Job End
                        ///Status Update in Fund Request Start
                        $update['status'] = "Transferred";
                        $update['decision_by'] = 1;
                        $update['decision_remark'] = "upi add money sucessfuly";
                        $update['transaction_number'] =  $utr !== '' ? $utr : $orderId;
                        $update['decision_date'] = Carbon::now();
                        $fundRequestId = (int) $report->id;
                        $report = DB::table('fund_requests')->where('id', $fundRequestId)->update($update);
                        ///Status Update in Fund Request End
                        DB::commit();
                        try {
                            \App\Services\BillingDocumentService::issueForTransferredFund($fundRequestId);
                        } catch (\Throwable $e) {
                        }
                        return response()->json(array(
                            'type' => 'success',  
                            'message' => "Your wallet has been credited."
                        ));
                    } catch (\Exception $e) {
                        DB::rollback();
                        return response()->json(array(
                            'type' => 'error',  
                            'message' => "Something Went Wrong."
                        ));
                    }
                    
                }else if(in_array($status, ['failed', 'failure', 'fail', 'cancelled', 'canceled'], true)){
                    $update['status'] = "Rejected";
                    $update['decision_by'] = 1;
                    $update['transaction_number'] = $orderId;
                    $update['decision_remark'] = "instant add money rejected";
                    $update['decision_date'] = Carbon::now();
                    $report = DB::table('fund_requests')->where('id', $report->id)->update($update);
                    return response()->json(array(
                        'type' => 'success',  
                        'message' => "Your transaction is failed."
                    ));
                }else{
                    return response()->json(array(
                        'type' => 'warning',  
                        'message' => "Your transaction is hold contact service provider."
                    ));
                }
            }else{
                return response()->json(array(
                    'type' => 'error',  
                    'message' => "record not found."
                ));
            }
        }else{
            return response()->json(array(
                'type' => 'error',  
                'message' => "order id not found."
            ));
        }
    }

    /**
     * Save the UTR on a Pending fund request. The wallet is credited only after admin Approve.
     */
    private function saveUtrForAdminApproval(Request $post, string $utr)
    {
        $stopped = \App\Services\SystemSettingService::blockedMessage();
        if ($stopped) {
            return response()->json(['type' => 'error', 'message' => $stopped]);
        }
        if (strlen($utr) < 6) {
            return response()->json(['type' => 'error', 'message' => 'Enter a valid UTR / reference number.']);
        }
        $amount = (float) $post->input('amount');
        if ($amount < 1) {
            return response()->json(['type' => 'error', 'message' => 'Enter a valid amount.']);
        }

        if (isset($post->login_key)) {
            $user = DB::table('users')->where('login_key', $post->login_key)->where('id', $post->user_id)->first();
        } else {
            $user = DB::table('users')->where('id', Session::get('user_id'))->first();
        }
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.']);
        }

        $dup = DB::table('fund_requests')
            ->where('transaction_number', $utr)
            ->whereIn('status', ['Pending', 'Transferred'])
            ->exists();
        if ($dup) {
            return response()->json(['type' => 'error', 'message' => 'This UTR / reference is already used.']);
        }

        $orderHint = trim((string) ($post->input('order_id') ?: $post->input('client_ref_id') ?: ''));
        $now = Carbon::now();

        $pending = null;
        if ($orderHint !== '') {
            $pending = DB::table('fund_requests')
                ->where('order_id', $orderHint)
                ->where('user_id', $user->id)
                ->where('status', 'Pending')
                ->first();
        }
        if (! $pending) {
            $pending = DB::table('fund_requests')
                ->where('user_id', $user->id)
                ->where('status', 'Pending')
                ->where('amount', $amount)
                ->whereIn('upi', [1, 2])
                ->where(function ($q) {
                    $q->whereNull('transaction_number')->orWhere('transaction_number', '');
                })
                ->orderByDesc('id')
                ->first();
        }

        $orderId = $pending->order_id ?? ('FND'.date('YmdHis').rand(11111, 999999));
        if ($pending) {
            DB::table('fund_requests')->where('id', $pending->id)->update([
                'transaction_number' => $utr,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('fund_requests')->insert([
                'user_id' => $user->id,
                'request_to' => 1,
                'bank_id' => 1,
                'amount' => $amount,
                'request_date' => $now,
                'status' => 'Pending',
                'transfer_mode' => 'UPI',
                'transaction_number' => $utr,
                'remark' => 'UTR '.$utr,
                'slip_image' => 'slip_image.png',
                'order_id' => $orderId,
                'upi' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return response()->json([
            'type' => 'success',
            'success' => true,
            'message' => 'UTR saved. Wallet will be credited after admin approval.',
            'data' => [
                'order_id' => $orderId,
                'status' => 'Pending',
                'amount' => $amount,
                'transaction_number' => $utr,
            ],
        ]);
    }

    private function gatewayCompany()
    {
        try {
            $company = DB::table('companies')->where('id', 1)->first();
            if ($company) {
                return $company;
            }
            $host = (string) (request()->getHost() ?: ($_SERVER['HTTP_HOST'] ?? ''));
            $company = DB::table('companies')->where('status', '1')->where('domain', $host)->first();

            return $company ?: DB::table('companies')->where('status', '1')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function callbackValue(Request $post, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $post->input($key);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }
        $raw = json_decode((string) $post->getContent(), true);
        if (is_array($raw)) {
            foreach ($keys as $key) {
                if (isset($raw[$key]) && is_scalar($raw[$key]) && trim((string) $raw[$key]) !== '') {
                    return trim((string) $raw[$key]);
                }
            }
        }

        return '';
    }


}
