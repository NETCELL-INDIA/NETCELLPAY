<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Session;

class allUpiMoneyController extends Controller
{
    /**
     * Instant Add Money via QR — uses company UPI VPA (gateway1) when gateway2 is off.
     * Creates a Pending fund_requests row (upi=2) and returns upi:// + pay page URL.
     */
    public function addMoneyRequestSubmit(Request $post)
    {
        $utr = trim((string) (
            $post->input('utr_number')
            ?: $post->input('transaction_number')
            ?: $post->input('txn_id')
            ?: $post->input('reference_no')
            ?: ''
        ));
        if ($utr !== '') {
            // Save the UTR as Pending. Admin Approve credits the wallet.
            return app(addMoneyController::class)->addMoneyRequestSubmit($post);
        }

        $stopped = \App\Services\SystemSettingService::blockedMessage();
        if ($stopped) {
            return response()->json(['type' => 'error', 'message' => $stopped]);
        }
        if (isset($post->login_key)) {
            $youpiUser = DB::table('users')->where('login_key', $post->login_key)->where('id', $post->user_id)->first();
        } else {
            $youpiUser = DB::table('users')->where('id', Session::get('user_id'))->first();
        }
        if (\App\Services\Youpi\YoupiClient::configured()) {
            if (! $youpiUser) {
                return response()->json(['type' => 'error', 'message' => 'Login details were not found.']);
            }
            $checkout = app(\App\Services\Youpi\YoupiPaymentService::class)->appCheckout($youpiUser, $post->input('amount'));

            return response()->json($checkout['body'], $checkout['http']);
        }

        $company = $this->gatewayCompany();

        $upiId = $this->resolveQrUpiId($company);
        if (! $company || $upiId === '') {
            return response()->json([
                'type' => 'error',
                'message' => 'QR payment is off. Set a UPI ID in Payment Gateway settings.',
            ]);
        }

        $minimum = (float) ($company->payment_gateway2_min ?? $company->payment_gateway_min ?? 1);
        $maximum = (float) ($company->payment_gateway2_max ?? $company->payment_gateway_max ?? 0);
        if ($minimum <= 0) {
            $minimum = 1;
        }
        $amount = (float) $post->input('amount');
        if ($amount < $minimum || ($maximum > 0 && $amount > $maximum)) {
            return response()->json([
                'type' => 'error',
                'message' => 'Amount must be between '.$minimum.' and '.$maximum.'.',
            ]);
        }

        if (isset($post->login_key)) {
            $user = DB::table('users')->where('login_key', $post->login_key)->where('id', $post->user_id)->first();
        } else {
            $user = DB::table('users')->where('id', Session::get('user_id'))->first();
        }
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.']);
        }

        $orderId = 'QR'.date('YmdHis').rand(11111, 999999);
        DB::table('fund_requests')->insert([
            'user_id' => $user->id,
            'request_to' => 1,
            'bank_id' => 1,
            'amount' => $amount,
            'request_date' => Carbon::now(),
            'status' => 'Pending',
            'transfer_mode' => 'UPI QR',
            'transaction_number' => '',
            'remark' => 'Pay QR to '.$upiId,
            'slip_image' => 'slip_image.png',
            'order_id' => $orderId,
            'upi' => 2,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $upiUrl = $this->upiIntentUrl($upiId, $amount, $orderId);

        return response()->json([
            'type' => 'success',
            'message' => 'Scan QR and pay '.$amount.' to '.$upiId,
            'pay_url' => url('pay/upi/'.$orderId),
            'upi_url' => $upiUrl,
            'upi_id' => $upiId,
            'order_id' => $orderId,
            'qr_data' => $upiUrl,
        ]);
    }

    public function AddMoneyStatus(Request $post, $order_id)
    {
        $lookupId = trim((string) ($order_id !== '' ? $order_id : $post->input('order_id')));
        if ($lookupId === '') {
            return response()->json(['type' => 'error', 'message' => 'order id not found.']);
        }
        $report = \Illuminate\Support\Facades\Schema::hasTable('fund_requests')
            ? DB::table('fund_requests')->where('order_id', $lookupId)->first()
            : null;
        if (! $report) {
            $youpiStatus = app(\App\Services\Youpi\YoupiPaymentService::class)->appOrderStatus($lookupId);
            if ($youpiStatus !== null) {
                return response()->json($youpiStatus);
            }

            return response()->json(['type' => 'error', 'message' => 'record not found.']);
        }
        if ($report->status == 'Transferred') {
            try {
                \App\Services\BillingDocumentService::issueForTransferredFund((int) $report->id);
            } catch (\Throwable $e) {
            }
            $data = \App\Services\BillingDocumentService::statusPayload($report);
            $data['status'] = 'Success';
            $data['type'] = 'success';
            $data['message'] = 'Payment successful. Wallet has been credited.';

            return response()->json($data);
        }
        if ($report->status == 'Rejected') {
            return response()->json([
                'status' => 'Failed',
                'type' => 'success',
                'message' => 'transaction is failed.',
            ]);
        }
        if ($report->status == 'Pending') {
            return response()->json([
                'status' => 'Pending',
                'type' => 'success',
                'message' => 'Waiting for the payment company to confirm this payment.',
            ]);
        }

        return response()->json(['type' => 'error', 'message' => 'status not found.']);
    }

    public function AddMoneyCheckStatus(Request $post, $order_id)
    {
        $data['order_id'] = $order_id;

        return view('users.fund.qr-code-check-status', $data);
    }

    public function AddMoneyCallback(Request $post)
    {
        if ($post->ip() != '198.38.88.206') {
            Log::warning('QR add-money callback rejected', [
                'ip' => $post->ip(),
                'order' => $this->callbackValue($post, ['order_id', 'orderId']),
            ]);

            return response()->json([
                'type' => 'error',
                'message' => 'please point ip address.',
            ]);
        }
        $orderId = $this->callbackValue($post, ['order_id', 'orderId']);
        $status = strtoupper($this->callbackValue($post, ['status']));
        if ($orderId === '') {
            return response()->json(['type' => 'error', 'message' => 'order id not found.']);
        }
        $report = DB::table('fund_requests')->where('order_id', $orderId)->where('status', 'Pending')->where('upi', 2)->first();
        if (! $report) {
            return response()->json(['type' => 'error', 'message' => 'record not found.']);
        }
        if (in_array($status, ['SUCCESS', 'SUCCESSFUL', 'CAPTURED', 'PAID', 'COMPLETED'], true)) {
            DB::beginTransaction();
            try {
                $user = DB::table('users')->where('id', $report->user_id)->first();
                DB::table('reports')->insert([
                    'user_id' => $user->id,
                    'credit_user_id' => 1,
                    'debit_user_id' => 0,
                    'amount' => $report->amount,
                    'total_amount' => $report->amount,
                    'fund_type' => 'Credit',
                    'transaction_type' => 'Upi Add Money',
                    'remark' => 'upi add money sucessfuly',
                    'order_id' => $report->order_id,
                    'status' => 'Success',
                    'opening_balance' => $user->wallet_balance,
                    'closing_balance' => $user->wallet_balance + $report->amount,
                    'transaction_date' => Carbon::now().':'.rand(111, 999),
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
                $user_data = DB::table('users')->where('id', $user->id)->first(['id', 'first_name', 'mobile_number']);
                DB::table('users')->where('id', $user->id)->update(['wallet_balance' => $user->wallet_balance + $report->amount]);
                $CURRENT_BALANCE = DB::table('users')->where('id', $user_data->id)->first();

                $slug = 'fund_receive';
                $type = 'Credit';
                $sms_tmp = DB::table('sms_templates')->where('slug', $slug)->first(['template_id', 'content', 'status']);
                $content = $sms_tmp->content;
                $content = str_replace('{NAME}', ''.$user_data->first_name.'', $content);
                $content = str_replace('{TYPE}', ''.$type.'', $content);
                $content = str_replace('{AMOUNT}', ''.$report->amount.'', $content);
                $content = str_replace('{BY}', 'Payment Gateway', $content);
                $content = str_replace('{CURRENT_BALANCE}', ''.$CURRENT_BALANCE->wallet_balance.'', $content);
                \helpers::sendQueuedWhatsapp($slug, $user_data->id, (string) $user_data->mobile_number, $content, $sms_tmp);

                $update = [
                    'status' => 'Transferred',
                    'decision_by' => 1,
                    'decision_remark' => 'upi add money sucessfuly',
                    'transaction_number' => $orderId,
                    'decision_date' => Carbon::now(),
                ];
                $fundRequestId = (int) $report->id;
                DB::table('fund_requests')->where('id', $fundRequestId)->update($update);
                DB::commit();
                try {
                    \App\Services\BillingDocumentService::issueForTransferredFund($fundRequestId);
                } catch (\Throwable $e) {
                }

                return response()->json([
                    'type' => 'success',
                    'message' => 'Your wallet has been credited.',
                ]);
            } catch (\Exception $e) {
                DB::rollback();

                return response()->json([
                    'type' => 'error',
                    'message' => 'Something Went Wrong.',
                ]);
            }
        }
        if (in_array($status, ['FAILED', 'FAILURE', 'FAIL', 'CANCELLED', 'CANCELED'], true)) {
            DB::table('fund_requests')->where('id', $report->id)->update([
                'status' => 'Rejected',
                'decision_by' => 1,
                'transaction_number' => $orderId,
                'decision_remark' => 'instant add money rejected',
                'decision_date' => Carbon::now(),
            ]);

            return response()->json([
                'type' => 'success',
                'message' => 'Your transaction is failed.',
            ]);
        }

        return response()->json([
            'type' => 'warning',
            'message' => 'Your transaction is hold contact service provider.',
        ]);
    }

    private function resolveQrUpiId($company): string
    {
        if (! $company) {
            return '';
        }
        // Prefer dedicated QR gateway key when enabled and looks like a VPA.
        if ((int) ($company->payment_gateway2 ?? 0) === 1) {
            $key2 = \helpers::upiVpa((string) ($company->payment_gateway2_key ?? ''));
            if ($key2 !== '') {
                return $key2;
            }
        }
        // Fallback: same Instant UPI VPA — QR works even when Instant intent is off.
        $key = \helpers::upiVpa((string) ($company->payment_gateway_key ?? ''));
        if ($key !== '') {
            return $key;
        }

        return '';
    }

    private function upiIntentUrl(string $upiId, float $amount, string $orderId): string
    {
        return 'upi://pay?pa='.rawurlencode($upiId)
            .'&pn='.rawurlencode('NETCELL PAY')
            .'&am='.rawurlencode(number_format($amount, 2, '.', ''))
            .'&cu=INR&tn='.rawurlencode('Add Money '.$orderId);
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
