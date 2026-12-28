<?php



namespace App\Http\Controllers\Users;



use App\Http\Controllers\Controller;

use App\Services\PlanInfoFetchService;

use Illuminate\Http\Request;

use Carbon\Carbon;

use Illuminate\Support\Facades\DB;

use Session;

use Illuminate\Support\Str;

class RechargeController extends Controller

{

    public function mobileIndex(Request $post)

    {

        return view('users.services.mobile');

    }



    public function dthIndex(Request $post)

    {

        return view('users.services.dth');

    }

    public function postpaidIndex(Request $post)

    {

        return view('users.services.postpaid');

    }





    private function currentWalletBalance($userId): float
    {
        return round((float) DB::table('users')->where('id', $userId)->value('wallet_balance'), 2);
    }

    private function withApiWalletBalance(array $payload, $user): array
    {
        $apiPartner = request()->filled('api_key') || request()->attributes->get('netcell_api_partner');
        if ($user && !empty($user->id) && $apiPartner) {
            $payload['balance'] = $this->currentWalletBalance($user->id);
            $stateId = (int) ($payload['state_id'] ?? 0);
            if ($stateId <= 0) {
                $stateId = (int) request()->input('state_id');
            }
            if ($stateId <= 0 && ! empty($payload['id'])) {
                $stateId = (int) DB::table('reports')->where('id', (int) $payload['id'])->value('state_id');
            }
            if ($stateId <= 0 && isset($payload['data']) && is_object($payload['data'])) {
                $stateId = (int) ($payload['data']->state_id ?? 0);
            }
            $circle = $stateId > 0
                ? (string) DB::table('states')->where('id', $stateId)->value('state_name')
                : '';
            if ($circle !== '') {
                $payload['state_id'] = $stateId;
                $payload['state_name'] = $circle;
                $payload['circle'] = $circle;
            }
            if (isset($payload['data']) && is_object($payload['data'])) {
                $payload['data']->balance = $payload['balance'];
                if ($circle !== '') {
                    $payload['data']->state_name = $circle;
                    $payload['data']->circle = $circle;
                }
            }
        }
        return $payload;
    }

    public function finalApiCheck($post,$user) {

        $array_routes = [];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('routes_settings')) {
                $routes = DB::table('routes_settings')->orderBy('priority', 'ASC')->where('status', 1)->get('route_code');
                foreach ($routes as $route) {
                    $array_routes[] = $route->route_code;
                }
            }
        } catch (\Throwable $e) {
            $array_routes = [];
        }

        if (empty($array_routes)) {
            $array_routes = ['amount_wize', 'user_wize', 'state_wize', 'provider'];
        }

        $packApi = \App\Services\RechargeAmountRoute::apiId((int) ($post->provider_id ?? 0), (float) ($post->amount ?? 0));
        if ($packApi > 0) {
            return $packApi;
        }

        foreach ($array_routes as $route) {
            $route_api_id = \helpers::checkApis($route, $post, $user);
            if ($route_api_id != 0) {
                return $route_api_id;
            }
        }

        $provider = DB::table('providers')->where('id', $post->provider_id)->first();
        return (int) ($provider->api_id ?? 0);
    }

    /**
     * Android / web pre-check: same rules as rechargeCall, no wallet debit.
     * Refresh pending status before blocking; never auto-marks Failed.
     */
    public function checkDuplicateRecharge(Request $post)
    {
        $json = json_decode($post->getContent(), true);
        if (is_array($json)) {
            $post->merge($json);
        }

        if ($post->filled('api_key')) {
            $user = DB::table('users')->where('api_key', $post->api_key)->first();
        } elseif ($post->filled('login_key')) {
            $user = DB::table('users')->where('login_key', $post->login_key)->where('id', $post->user_id)->first();
        } else {
            $user = DB::table('users')->where('id', Session::get('user_id'))->where('login_key', Session::get('login_key'))->first();
        }

        if (! $user) {
            return response()->json([
                'status' => 'Failed',
                'type' => 'error',
                'message' => 'Unauthorized',
                'duplicate_check_status' => 'ERROR',
            ]);
        }

        $rules = [
            'provider_id' => 'required|numeric',
            'number' => 'required',
            'amount' => 'required|numeric|min:1',
        ];
        $validator = \Validator::make($post->all(), $rules);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'Failed',
                'type' => 'error',
                'message' => $validator->errors()->first(),
                'duplicate_check_status' => 'ERROR',
            ]);
        }

        $channel = 'CHECK';
        $dup = \App\Services\DuplicateRechargeGuard::checkAndLog(
            (int) $user->id,
            $post->number,
            $post->amount,
            $post->provider_id,
            $channel,
            true
        );
        if ($dup) {
            return response()->json(\App\Services\DuplicateRechargeGuard::blockResponsePayload($dup));
        }

        $minutes = \App\Services\DuplicateRechargeGuard::intervalMinutes();

        return response()->json([
            'status' => 'Success',
            'type' => 'success',
            'message' => 'Clear to recharge',
            'duplicate_check_status' => $minutes <= 0 ? 'DISABLED' : 'CLEAR',
            'configured_interval' => $minutes,
            'show_prevention_time' => false,
            'remaining_block_time' => '0s',
            'remaining_seconds' => 0,
            'previous_transaction_id' => null,
            'previous_status' => null,
            'previous_recharge_at' => null,
        ]);
    }

    public function rechargeCall(Request $post)

    {

        @set_time_limit(120);
        @ignore_user_abort(true);
            	

        $rules = array(

            'provider_id' => 'required|numeric',

            'service_id' => 'required|numeric',

            'state_id' => 'numeric',

            'number' => 'required|min:4|max:20',

            'amount' => 'required|numeric|min:1',

        );

        if (!$post->filled('api_key')) {
            $rules['pin'] = 'required|digits:4';
        }



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => $error

            ));

        }
		$incomingState = '';
		foreach (['state_id', 'circle_id', 'circle', 'state'] as $stateKey) {
			$value = trim((string) $post->input($stateKey, ''));
			if ($value !== '' && $value !== '0' && $value !== '40') {
				$incomingState = $value;
				break;
			}
		}
		$mobileDigits = preg_replace('/\D/', '', (string) $post->number) ?? '';
		$serviceId = (int) $post->input('service_id');
		// Mobile uses the same Operator/Circle Fetch the app shows. That result stays.
		$fromFetch = ($serviceId !== 2 && strlen($mobileDigits) >= 10)
			? PlanInfoFetchService::operatorFetchStateId(substr($mobileDigits, -10))
			: null;
		if ($fromFetch !== null) {
			$resolvedState = $fromFetch;
		} else {
			$circleMissing = $incomingState === '' || $incomingState === '0' || $incomingState === '40';
			$resolvedState = $circleMissing
				? 0
				: PlanInfoFetchService::resolvePortalStateId($incomingState, $mobileDigits);
		}
		$post['state_id'] = $resolvedState > 0 ? $resolvedState : 0; 
        if (isset($post->api_key)) {
            $post->attributes->set('netcell_api_partner', 1);

            $rules = array(

                'request_order_id' => 'required',

            );

            $validator = \Validator::make($post->all(), array_reverse($rules));

            if ($validator->fails()) {

                foreach ($validator->errors()->messages() as $key => $value) {

                    $error = $value[0];

                }

                return response()->json(array(

                    'status' => 'Failed',

                    'type' => 'error',

                    'message' => $error

                ));

            }

            $user = DB::table('users')->where('api_key', $post->api_key)->first();

            if (!$user) {
                return response()->json(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'user not found'
                ));
            }

            $request_order_id = DB::table('reports')->where('user_id', $user->id)->where('request_order_id', $post->request_order_id)->first();

            if ($request_order_id) {

                return response()->json(array(

                    'status' => 'Failed',

                    'type' => 'error',

                    'message' => "request order id already exists."

                ));

            }

            $post['path'] = "Api";

        } else if (isset($post->login_key)) {

            $user = DB::table('users')->where('login_key', $post->login_key)->where('id', $post->user_id)->first();

            $post['path'] = "App";

        } else {

            $user = DB::table('users')->where('id', Session::get('user_id'))->where('login_key', Session::get('login_key'))->first();

            $post['path'] = "Web";

        }

        $stopped = \App\Services\SystemSettingService::blockedMessage();
        if ($stopped) {
            return response()->json(array(
                'status' => 'Failed',
                'type' => 'error',
                'message' => $stopped
            ));
        }

        //return $user;



        if (!$user) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "user not found"

            ));

        }



        if ($user->status != 1) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Account Not Active.Contact To Admin"

            ));

        }

        //User Wize Service Active/Deactive

        if (($post['path'] ?? '') !== 'Api' && !\helpers::verifyUserPin($user->t_pin, $post->pin)) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Wrong Pin"

            ));

        }



        if ($user->wallet_balance < $post->amount) {

            return response()->json($this->withApiWalletBalance(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "You Have Insufficient your Wallet Balance"

            ), $user));

        }



        if (($user->wallet_balance - $post->amount) > ($user->minium_balance)) {



        } else {

            return response()->json($this->withApiWalletBalance(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Please contact your admin your minimum maintain balance is " . $user->minium_balance

            ), $user));

        }



        $provider = DB::table('providers')->where('id', $post->provider_id)->first();



        if (!$provider || \helpers::providerIsDeleted($provider)) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Wrong Provider Id"

            ));

        }



        if ($provider->status == 0) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "This time " . $provider->provider_name . " provider deactive please try again."

            ));

        }

        if (\helpers::isUserServiceLocked($user->id, $provider->service_id)) {
            return response()->json(array(
                'status' => 'Failed',
                'type' => 'error',
                'message' => 'This service is locked for your account. Contact admin.'
            ));
        }

        $serviceOff = \App\Services\SystemSettingService::serviceDisabledMessage($provider);
        if ($serviceOff) {
            return response()->json(array(
                'status' => 'Failed',
                'type' => 'error',
                'message' => $serviceOff
            ));
        }



        if (($provider->provider_down ?? 0) == 1) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "This time " . $provider->provider_name . " provider down please try again."

            ));

        }

        if (\helpers::isProviderDownForUser($provider->id, $user->id)) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "This time " . $provider->provider_name . " provider down please try again."

            ));

        }





        $amountLimit = \helpers::operatorAmountLimitMessage($provider, $post->amount);
        if ($amountLimit) {
            return response()->json(array(
                'status' => 'Failed',
                'type' => 'error',
                'message' => $amountLimit
            ));
        }

        $denomBlock = \helpers::blockedDenominationMessage($user->id ?? 0, $post->provider_id, $post->amount);
        if ($denomBlock) {
            return response()->json(array(
                'status' => 'Failed',
                'type' => 'error',
                'message' => $denomBlock
            ));
        }

        ////Validation Check  Block Amount

        $chk_block_amount = DB::table('amount_blocks')->where('provider_id', $post->provider_id)->where('status', 1)->first();

        if ($chk_block_amount) {

            $amounts = explode(",", $chk_block_amount->amount);

            foreach ($amounts as $amount) {

                if ($post->amount == $amount) {

                    return response()->json(array(

                        'status' => 'Failed',

                        'type' => 'error',

                        'message' => "This amount block please contact your admin."

                    ));

                }

            }

        }

        ////Validation Check  Block Amount



        ///Routes APi Check Start

        

        $api_id = $this->finalApiCheck($post,$user);





        if ($api_id == 0) {

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "please contact to service provider.Api Connections Error"

            ));

        }

        

        ///Routes APi Check Start









        





        //return $api_id;



        if ((int) $provider->service_id === 2) {
            $customerId = trim((string) (
                $post->input('customer_id')
                ?: $post->input('subscriber_id')
                ?: $post->input('dth_number')
                ?: $post->input('vc_number')
                ?: ''
            ));
            if ($customerId !== '') {
                $post->merge(['number' => $customerId]);
            }
            $dthNumber = trim((string) $post->number);
            $registeredMobile = trim((string) ($user->mobile_number ?? ''));
            if ($customerId === '' && $registeredMobile !== '' && $dthNumber === $registeredMobile) {
                return response()->json(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'Enter the DTH Customer ID. Do not use the registered mobile number.'
                ));
            }
            if ($dthNumber === '' || strlen($dthNumber) < 4) {
                return response()->json(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'Enter the DTH Customer ID / Subscriber ID.'
                ));
            }
        }

        $channel = (($post['path'] ?? '') === 'Api' || $post->filled('api_key')) ? 'API' : (request()->is('api/*') ? 'APP' : 'WEB');
        $dupLock = \App\Services\DuplicateRechargeGuard::acquireSubmitLock(
            (int) $user->id,
            $post->number,
            $post->amount,
            $post->provider_id
        );
        if ($dupLock === null) {
            return response()->json(\App\Services\DuplicateRechargeGuard::lockUnavailablePayload());
        }
        $dupLockOpen = true;
        $releaseDupLock = function () use (&$dupLock, &$dupLockOpen) {
            if ($dupLockOpen) {
                \App\Services\DuplicateRechargeGuard::releaseSubmitLock($dupLock);
                $dupLockOpen = false;
            }
        };
        // Refresh-before-block lives inside checkAndLog/evaluate (never auto-FAIL).
        $dup = \App\Services\DuplicateRechargeGuard::checkAndLog(
            (int) $user->id,
            $post->number,
            $post->amount,
            $post->provider_id,
            $channel,
            true
        );
        if ($dup) {
            $releaseDupLock();

            return response()->json(\App\Services\DuplicateRechargeGuard::blockResponsePayload($dup));
        }





        $post['order_id'] = "RC" . date("YmdHis") . rand(11111, 999999) . rand(1, 3) . rand(3, 6) . rand(6, 9);

        $post['commission'] = \helpers::getCommission($post->amount, $user->scheme_id, $post->provider_id, $user->role_id);

        $total_amount = $post->amount;

        $post['user_id'] = $user->id;

        $post['number'] = $post->number;

        $post['amount'] = $post->amount - $post['commission'];

        $post['total_amount'] = $total_amount;

        $post['admin_commission'] = 0;

        $post['api_commission'] = 0;

        $post['fund_type'] = "Debit";

        $txnType = $post->transaction_type ?? 'Recharge';
        if (!in_array($txnType, ['Recharge', 'Bill Pay', 'Bill Payment'], true)) {
            $txnType = 'Recharge';
        }
        $post['transaction_type'] = $txnType;

        $post['transaction_date'] = Carbon::now() . ":" . rand(111, 999);

        $post['created_at'] = Carbon::now();

        $post['updated_at'] = Carbon::now();

        $post['provider_id'] = $post->provider_id;

        $post['service_id'] = $provider->service_id;

        $post['state_id'] = $post->state_id;

        $post['api_id'] = $api_id;

        $post['remark'] = ($txnType === 'Recharge' ? 'Recharge' : 'Bill Pay') . " For Rs. " . $total_amount . " Number " . $post->number;

        $post['status'] = "Pending";



        $post['ip_address'] = \helpers::getIp();

        $post['opening_balance'] = $user->wallet_balance;

        $provider_code = \helpers::ApiProviderCode($api_id, $post->provider_id);



        if ($post['commission'] == 0) {
            $releaseDupLock();

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Your commission not set. Contact your parent"

            ));

        }



        if ($provider_code == 0 || $provider_code == "") {
            $releaseDupLock();

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Please contact admin error operator code"

            ));

        }

        //unset($post['state_id']);

        unset($post['pin']);

        unset($post['_token']);

        unset($post['api_key']);

        unset($post['login_key']);

        //unset($post['user_id']);

        try {

            DB::beginTransaction();

            $lockedUser = DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            $needAmount = round((float) $post->total_amount, 2);
            $debitAmount = round((float) $post->amount, 2);

            if (! $lockedUser) {
                DB::rollBack();
                $releaseDupLock();

                return response()->json($this->withApiWalletBalance(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'You Have Insufficient your Wallet Balance',
                ), $user));
            }

            $minBalance = round((float) ($lockedUser->minium_balance ?? 0), 2);
            $lockedBalance = round((float) $lockedUser->wallet_balance, 2);

            if ($lockedBalance < $needAmount) {
                DB::rollBack();
                $releaseDupLock();

                return response()->json($this->withApiWalletBalance(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'You Have Insufficient your Wallet Balance',
                ), $lockedUser ?: $user));
            }

            if (($lockedBalance - $needAmount) <= $minBalance) {
                DB::rollBack();
                $releaseDupLock();

                return response()->json($this->withApiWalletBalance(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'Please contact your admin your minimum maintain balance is '.$minBalance,
                ), $lockedUser));
            }

            $post['opening_balance'] = $lockedUser->wallet_balance;

            $debit = DB::table('users')
                ->where('id', $user->id)
                ->where('wallet_balance', '>=', $needAmount)
                ->whereRaw('ROUND(wallet_balance - ?, 2) > ?', [$needAmount, $minBalance])
                ->decrement('wallet_balance', $debitAmount);

            if (! $debit) {
                DB::rollBack();
                $releaseDupLock();

                return response()->json($this->withApiWalletBalance(array(
                    'status' => 'Failed',
                    'type' => 'error',
                    'message' => 'You Have Insufficient your Wallet Balance',
                ), $lockedUser));
            }

            if ($debit) {

                $user = DB::table('users')->where('id', $user->id)->first();

                //echo "<pre>";print_r($user);die;

                $post['closing_balance'] = $user->wallet_balance;

                $report = DB::table('reports')->insertGetId(\helpers::filterReportColumns($post->all()));

                DB::commit();
                // Pending row exists — release submit lock before supplier RunApi.
                $releaseDupLock();
                try {
                    \App\Services\RetailerNoticeService::alertLowBalance((int) $user->id);
                } catch (\Throwable $e) {
                }







                if ($report) {

                    $api_result = \helpers::RunApi($api_id, $post->provider_id, $report, 'Recharge');

                    if ($api_result) {

                        if ($api_result['status'] == "Success") {

                            // Do not reset callback_status — ProcessRecharge may already have sent partner callback.
                            unset($api_result['callback_status']);

                            DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                            // ProcessRecharge may already have credited commission — avoid double credit.
                            $hasCommission = DB::table('reports')
                                ->where('parent__Id', $report)
                                ->where('transaction_type', 'Commission')
                                ->exists();
                            if (! $hasCommission) {
                                \helpers::SetCommission($report);
                            }

                            //return $set_com;die;

                        } else if ($api_result['status'] == "Failed") {

                            // ProcessRecharge (via RunApi) already tried all backup APIs and refunded once.
                            unset($api_result['callback_status']);
                            DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                            // Legacy nested backup/refund kept disabled — ProcessRecharge owns failover.
                            if (false) {

                            //DB::table('users')->where('id', $user->id)->increment('wallet_balance', $post->amount);

                            if ($provider->backup_api_id == 0) {

                                $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                \helpers::refund_row($report);

                            } else {

                                DB::table('reports')->where('id', $report)->update(['api_id' => $provider->backup_api_id]);

                                $api_result = \helpers::RunApi($provider->backup_api_id, $post->provider_id, $report, 'Recharge');

                                if ($api_result) {

                                    if ($api_result['status'] == "Success") {

                                        $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                        DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                        $set_com = \helpers::SetCommission($report);

                                        //return $set_com;die;

                                    } else if ($api_result['status'] == "Failed") {

                                        if ($provider->backup_api2_id == 0) {

                                            $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                            DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                            \helpers::refund_row($report);

                                        } else {

                                            DB::table('reports')->where('id', $report)->update(['api_id' => $provider->backup_api2_id]);

                                            $api_result = \helpers::RunApi($provider->backup_api2_id, $post->provider_id, $report, 'Recharge');

                                            if ($api_result) {

                                                if ($api_result['status'] == "Success") {

                                                    $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                                    DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                    $set_com = \helpers::SetCommission($report);

                                                    //return $set_com;die;

                                                } else if ($api_result['status'] == "Failed") {

                                                    //DB::table('users')->where('id', $user->id)->increment('wallet_balance', $post->amount);

                                                    // DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                    // \helpers::refund_row($report);

                                                    if ($provider->backup_api3_id == 0) {

                                                        $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                                        DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                        \helpers::refund_row($report);

                                                    } else {

                                                        DB::table('reports')->where('id', $report)->update(['api_id' => $provider->backup_api3_id]);

                                                        $api_result = \helpers::RunApi($provider->backup_api3_id, $post->provider_id, $report, 'Recharge');

                                                        if ($api_result) {

                                                            if ($api_result['status'] == "Success") {

                                                                $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                                                DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                                $set_com = \helpers::SetCommission($report);

                                                                //return $set_com;die;

                                                            } else if ($api_result['status'] == "Failed") {

                                                                $api_result['callback_status'] = \helpers::isApiPartnerPath($post->path ?? '') ? 0 : 1;

                                                                //DB::table('users')->where('id', $user->id)->increment('wallet_balance', $post->amount);

                                                                DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                                \helpers::refund_row($report);

                                                            } else {

                                                                DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                            }



                                                            $data_show['number'] = $post->number;

                                                            $data_show['status'] = $api_result['status'];

                                                            $data_show['amount'] = $total_amount;

                                                            $data_show['order_id'] = $api_result['order_id'];

                                                            if (isset($post->api_key)) {

                                                                $data_show['request_order_id'] = $post->request_order_id;

                                                            }

                                                            $data_show['operator_id'] = $api_result['operator_id'];

                                                            $data_show['type'] = "success";

                                                            $data_show['remark'] = \helpers::retailerRechargeMessage($api_result['status'] ?? '', $total_amount, $post->number ?? '');

                                                            $data_show['message'] = $data_show['remark'];

                                                            $data_show['commission'] = 0;

                                                            $data_show['id'] = $report;

                                                            $data_show['date_time'] = Carbon::now();

                                                            if ($api_result['status'] == "Success" || $api_result['status'] == "Pending") {

                                                                $data_show['commission'] = $post->commission;

                                                            }

                                                            return response()->json($this->withApiWalletBalance($data_show, $user));

                                                        }

                                                    }

                                                } else {

                                                    DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                                }



                                                $data_show['number'] = $post->number;

                                                $data_show['status'] = $api_result['status'];

                                                $data_show['amount'] = $total_amount;

                                                $data_show['order_id'] = $api_result['order_id'];

                                                if (isset($post->api_key)) {

                                                    $data_show['request_order_id'] = $post->request_order_id;

                                                }

                                                $data_show['operator_id'] = $api_result['operator_id'];

                                                $data_show['type'] = "success";

                                                $data_show['remark'] = \helpers::retailerRechargeMessage($api_result['status'] ?? '', $total_amount, $post->number ?? '');

                                                $data_show['message'] = $data_show['remark'];

                                                $data_show['commission'] = 0;

                                                $data_show['id'] = $report;

                                                $data_show['date_time'] = Carbon::now();

                                                if ($api_result['status'] == "Success" || $api_result['status'] == "Pending") {

                                                    $data_show['commission'] = $post->commission;

                                                }

                                                return response()->json($this->withApiWalletBalance($data_show, $user));

                                            }

                                        }

                                    } else {

                                        DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                                    }



                                    $data_show['number'] = $post->number;

                                    $data_show['status'] = $api_result['status'];

                                    $data_show['amount'] = $total_amount;

                                    $data_show['order_id'] = $api_result['order_id'];

                                    if (isset($post->api_key)) {

                                        $data_show['request_order_id'] = $post->request_order_id;

                                    }

                                    $data_show['operator_id'] = $api_result['operator_id'];

                                    $data_show['type'] = "success";

                                    $data_show['remark'] = \helpers::retailerRechargeMessage($api_result['status'] ?? '', $total_amount, $post->number ?? '');

                                    $data_show['message'] = $data_show['remark'];

                                    $data_show['commission'] = 0;

                                    $data_show['id'] = $report;

                                    $data_show['date_time'] = Carbon::now();

                                    if ($api_result['status'] == "Success" || $api_result['status'] == "Pending") {

                                        $data_show['commission'] = $post->commission;

                                    }

                                    return response()->json($this->withApiWalletBalance($data_show, $user));

                                }

                            }

                            } // end if (false) — legacy nested backup disabled





                        } else {

                            DB::table('reports')->where('id', $report)->update(\helpers::safeReportApiUpdate($api_result));

                        }





                        $data_show['number'] = $post->number;

                        $data_show['status'] = $api_result['status'];

                        $data_show['amount'] = $total_amount;

                        $data_show['order_id'] = $api_result['order_id'];

                        if (isset($post->api_key)) {

                            $data_show['request_order_id'] = $post->request_order_id;

                        }

                        $data_show['operator_id'] = $api_result['operator_id'];

                        $data_show['type'] = "success";

                        $data_show['remark'] = \helpers::retailerRechargeMessage($api_result['status'] ?? '', $total_amount, $post->number ?? '');

                        $data_show['message'] = $data_show['remark'];

                        $data_show['commission'] = 0;

                        $data_show['id'] = $report;

                        $data_show['date_time'] = Carbon::now();

                        if ($api_result['status'] == "Success" || $api_result['status'] == "Pending") {

                            $data_show['commission'] = $post->commission;

                        }

                        return response()->json($this->withApiWalletBalance($data_show, $user));

                    }



                    //echo "<pre>";print_r($api_result);die;

                }





                // return response()->json(array(

                //     'type' => 'error',   

                //     'message' => "Transaction Is Hold Contact to Admin."

                // ));

            } else {

                DB::rollback();
                $releaseDupLock();

                return response()->json(array(

                    'status' => 'Failed',

                    'type' => 'error',

                    'message' => "Internal Server Error U"

                ));

            }

        } catch (\Throwable $th) {

            DB::rollBack();
            $releaseDupLock();

            try {
                DB::table('apilogs')->insert([
                    'url' => 'rechargeCall-error',
                    'modal' => 'Recharge',
                    'txnid' => $post['order_id'] ?? 'unknown',
                    'header' => json_encode([]),
                    'request' => json_encode($post->except(['pin', '_token'])),
                    'response' => $th->getMessage(),
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            } catch (\Throwable $e) {
                // ignore logging failure
            }

            return response()->json(array(

                'status' => 'Failed',

                'type' => 'error',

                'message' => "Internal Server Error"

            ));

        }

        //Ptd($post->all());

        //echo "<pre>";print_r($post->all());die;

    }



    public function providerStateList(Request $post)

    {

        $rules = array(

            'service' => 'required|numeric',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'type' => 'error',

                'message' => $error

            ));

        }

        $serviceId = (int) $post->service;
        $serviceIds = ($serviceId === 4) ? [4, 15] : [$serviceId];

        $provider = \helpers::providersForApp($serviceIds);

        $states = DB::table('states')->select('id', 'state_name')->where('status', 1)->get();

        if ($provider) {

            $data['type'] = 'success';

            $data['message'] = "Get sucessfuly";

            $data['provider'] = $provider;

            $data['state'] = $states;

        } else {

            $data['type'] = 'error';

            $data['message'] = "Something went wrong!";

        }

        return $data;

    }







    public function fetchAll(Request $post)

    {

        $table = "reports";

        $list = DB::table($table)

            ->where('user_id', Session::get('user_id'))

            ->whereIn('transaction_type', ['Recharge'])

            ->orderBy('id', 'DESC')->take(5)->get();

        //echo "<pre>";print_r($list);die;

        $output = '';

        if ($list->count() > 0) {

            $output .= '<table id="scroll-vertical" class="table table-bordered dt-responsive nowrap align-middle mdl-data-table" style="width:100%">

            <thead>

              <tr>

                <th>ID</th>

                <th>Transaction Details</th>

                <th>Order Id</th>

                <th>Operator Id</th>

                <th>Status</th>

                <th>Total Amount</th>

                <th>Amount</th>

                <th>Commission/Surcharge</th>

                <th>Action</th>

              </tr>

            </thead>

            <tbody>';

            $i = 1;

            foreach ($list as $list) {

                if ($list->status == "Success") {

                    $bg = "success";

                } elseif ($list->status == "Failed") {

                    $bg = "danger";

                } elseif ($list->status == "Refunded") {

                    $bg = "secondary";

                } else {

                    $bg = "warning";

                }

                if ($list->status == "Success" && $list->complaint_id == 0 && \helpers::reportAllowsComplaint($list)) {

                    $action = '<button type="submit" class="btn btn-secondary" id="receipt_btn" onclick="receiptView(`' . $list->id . '`)"><i class="ri-file-list-3-line"></i> Receipt</button>  <button type="submit" class="btn btn-warning" id="complaint_btn" onclick="complaintView(`' . $list->id . '`,`' . $list->order_id . '`)"><i class="ri-questionnaire-fill"></i> Complaint</button>';

                } else {

                    $action = '<h5>--</h5>';

                }



                $provider = DB::table('providers')->where('id', $list->provider_id)->first();

                $service = DB::table('services')->where('id', $list->service_id)->first();



                $output .= '<tr>

                <td>' . $i . '</td>

                <td>

                    ' . $list->transaction_date . ' </br>

                    Number : ' . $list->number . ' </br>

                    ' . Str::of($provider->provider_name)->upper() .

                    ' - ' . Str::of($service->service_name)->upper() .

                    ' - ' . Str::of($list->path)->upper() . '</br>

                </td>

                <td>' . $list->order_id . '</td>

                <td>' . $list->operator_id . '</td>

                <td>

                    <span class="badge rounded-pill text-bg-' . $bg . '">' . $list->status . '</span>

                </td>

                <td style="font-size: 18px;"> ₹ ' . $list->total_amount . '</td> 

                <td style="font-size: 18px;"> ₹ ' . $list->amount . '</td> 

                <td style="font-size: 18px;"> ₹ ' . $list->commission . '</td> 

                <td>

                ' . $action . '

                </td>

              </tr>';

                $i++;

            }

            $output .= '</tbody></table>';

            echo $output;

        } else {

            echo '<h4 class="text-center text-secondary my-3">No record found</h4>';

        }



    }





    public function getRechargeReciept(Request $post)

    {

        if (isset($post->api_key)) {

            $rules = array(

                'request_order_id' => 'required',

            );



            $validator = \Validator::make($post->all(), array_reverse($rules));

            if ($validator->fails()) {

                foreach ($validator->errors()->messages() as $key => $value) {

                    $error = $value[0];

                }

                return response()->json(array(

                    'type' => 'error',

                    'message' => $error

                ));

            }

            $user = DB::table('users')->where('api_key', $post->api_key)->first();

            if (!$user) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => "user not found"

                ));

            }

            $report_f = DB::table('reports')->where('request_order_id', $post->request_order_id)->where('user_id', $user->id)->first();

            if (!$report_f) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => "record not found"

                ));

            }

            $post['id'] = $report_f->id;

        } else {

            $rules = array(

                'id' => 'required|numeric',

            );



            $validator = \Validator::make($post->all(), array_reverse($rules));

            if ($validator->fails()) {

                foreach ($validator->errors()->messages() as $key => $value) {

                    $error = $value[0];

                }

                return response()->json(array(

                    'type' => 'error',

                    'message' => $error

                ));

            }

            if (isset($post->login_key)) {

                $user = DB::table('users')->where('id', $post->user_id)->where('login_key', $post->login_key)->first();

            } else {

                $user = DB::table('users')->where('id', Session::get('user_id'))->first();

            }

            if (!$user) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => "user not found"

                ));

            }



        }







        if ($user->status != 1) {

            return response()->json(array(

                'type' => 'error',

                'message' => "Account Not Active.Contact To Admin"

            ));

        }



        $reports = DB::table('reports')->select(

            'order_id',

            'reports.created_at',

            'reports.transaction_type',

            'reports.remark',

            'reports.path',

            'reports.status',

            'reports.operator_id',

            'reports.total_amount',

            'reports.amount',

            'reports.provider_id',

            'reports.service_id',

            'reports.request_order_id',

            'reports.commission',

            'reports.number',

            'reports.state_id',

            'users.mobile_number',

            'users.email_address',

            'users.outlet_name',

            'users.first_name',

            'users.middle_name',

            'users.last_name',

        )

            ->join('users', 'users.id', '=', 'reports.user_id')

            ->where('reports.user_id', $user->id)->where('reports.id', $post->id)->first();

        if ($reports) {

            $provider = DB::table('providers')->where('id', $reports->provider_id)->first();

            $service = DB::table('services')->where('id', $reports->service_id)->first();



            $data['type'] = 'success';

            $data['message'] = "Get sucessfuly";

            $data['provider'] = $provider->provider_name . " - " . $service->service_name . " - " . $reports->path;

            $data['provider_name'] = $provider->provider_name;

            if (in_array((string) ($reports->transaction_type ?? ''), ['Recharge', 'Bill Pay'], true)) {
                $reports->remark = \helpers::retailerRechargeMessage($reports->status, $reports->total_amount, $reports->number, $reports->transaction_type);
            }

            $data['data'] = $reports;

        } else {

            $data['type'] = 'error';

            $data['message'] = "Something went wrong!";

        }

        return $this->withApiWalletBalance($data, $user);

        //echo "<pre>";print_r("Shiba");die;

    }





    public function submitRechargeComplaint(Request $post)

    {





        if (isset($post->api_key)) {

            $rules = array(

                'order_id' => 'required',

                'subject' => 'required',

            );



            $validator = \Validator::make($post->all(), array_reverse($rules));

            if ($validator->fails()) {

                foreach ($validator->errors()->messages() as $key => $value) {

                    $error = $value[0];

                }

                return response()->json(array(

                    'type' => 'error',

                    'message' => $error

                ));

            }

            $user = DB::table('users')->where('api_key', $post->api_key)->first();

            if (!$user) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => "user not found"

                ));

            }

            $report_f = DB::table('reports')->where('order_id', $post->order_id)->where('user_id', $user->id)->first();

            if (!$report_f || !\helpers::reportAllowsComplaint($report_f)) {
                return response()->json(array(
                    'type' => 'error',
                    'message' => \helpers::complaintBlockMessage($report_f)
                ));
            }

            $post['id'] = $report_f->id;

            $path = "Api";

        } else {

            $rules = array(

                'id' => 'required|numeric',

                'subject' => 'required',

            );



            $validator = \Validator::make($post->all(), array_reverse($rules));

            if ($validator->fails()) {

                foreach ($validator->errors()->messages() as $key => $value) {

                    $error = $value[0];

                }

                return response()->json(array(

                    'type' => 'error',

                    'message' => $error

                ));

            }

            if (isset($post->login_key)) {

                $user = DB::table('users')->where('id', $post->user_id)->where('login_key', $post->login_key)->first();

            } else {

                $user = DB::table('users')->where('id', Session::get('user_id'))->first();

            }



            if (!$user) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => "user not found"

                ));

            }

            $path = "Web";

            if ($user->role_id == 3) {

                $path = "Api";

            }



            $check_complaint = DB::table('complaints')->where('report_id', $post->id)->where('status', "Open")->first();



            if ($check_complaint) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => "Complaint Already Submit Contact Service provider."

                ));

            }



        }



        //$user = DB::table('users')->where('id',Session::get('user_id'))->first();

        if ($user->status != 1) {

            return response()->json(array(

                'type' => 'error',

                'message' => "Account Not Active.Contact To Admin"

            ));

        }







        $report = DB::table('reports')
            ->where('user_id', $user->id)
            ->where('id', $post->id)
            ->where('complaint_id', 0)
            ->first();

        if (!$report || !\helpers::reportAllowsComplaint($report)) {
            return response()->json([
                'type' => 'error',
                'message' => \helpers::complaintBlockMessage($report),
            ]);
        }

        if ($report) {

            try {

                $request_id = "SR" . date("YmdHis") . rand(11111, 999999);

                $complaint = DB::table('complaints')->insertGetId([



                    'user_id' => $user->id,

                    'service_id' => $report->service_id,

                    'order_id' => $report->order_id,

                    'report_id' => $report->id,

                    'request_id' => $request_id,

                    'subject' => $post->subject,

                    'status' => "Open",

                    'path' => $path,

                    'callback_status' => 0,

                    'created_at' => Carbon::now(),

                    'updated_at' => Carbon::now()

                ]);

                DB::table('reports')->where('id', $post->id)->update([

                    'complaint_id' => $complaint

                ]);

                if ($complaint) {

                    $api_details = DB::table('apis')->where('id', $report->api_id)->first();
                    $note = \helpers::notifySupplierComplaint($api_details, $report, (string) $post->subject, $request_id);

                    return response()->json([
                        'type' => 'success',
                        'message' => 'Complaint number '.$request_id.' created. '.$note,
                        'complaint_number' => $request_id,
                        'request_id' => $request_id,
                        'complaint_id' => $complaint,
                        'order_id' => $report->order_id,
                        'status' => 'Open',
                    ]);

                }

            } catch (\Throwable $th) {

                return response()->json(array(

                    'type' => 'error',

                    'message' => 'Unable to submit complaint. Please try again.'

                ));

            }

        }

        return response()->json([
            'type' => 'error',
            'message' => 'Unable to submit complaint. Please try again.',
        ]);

    }



    public function RechargeCheckRofferFatch(Request $post)

    {



        $rules = array(

            'provider_id' => 'required|numeric',

            'number' => 'required|digits:10',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'type' => 'error',

                'message' => $error

            ));

        }



        // $user = DB::table('users')->where('id',Session::get('user_id'))->first();

        // if($user->status != 1){

        //     return response()->json(array(

        //         'type' => 'error',  

        //         'message' => "Account Not Active.Contact To Admin"

        //     )); 

        // }

        try {

        $providerId = (int) $post->provider_id;

        $serviceKey = PlanInfoFetchService::rofferServiceKey($providerId);

        $result = PlanInfoFetchService::fetch($serviceKey, function ($api) use ($post) {
            return PlanInfoFetchService::buildRofferUrl($api, (int) $post->provider_id, (string) $post->number);
        }, 'Roffer', 'ROF');

        $records = $result ? PlanInfoFetchService::extractRecords($result['response'] ?? null) : [];
        $offers = PlanInfoFetchService::realOfferRows($records);
        if ($offers !== []) {
            return response()->json([
                'type' => 'success',
                'message' => 'Fatch Successfully',
                'source' => 'roffer',
                'data' => array_values($offers),
            ]);
        }

        if (PlanInfoFetchService::rofferFallsBackToPlans($providerId)) {
            $plans = $this->rofferFallbackPlans($providerId, (string) $post->number, (int) $post->state_id);
            if ($plans !== []) {
                return response()->json([
                    'type' => 'success',
                    'message' => 'No special offers for this number. Showing operator plans.',
                    'source' => 'plans',
                    'data' => array_values($plans),
                ]);
            }

            return response()->json([
                'type' => 'error',
                'message' => 'No offers or plans found for this number. Please select the state and use Plan Details.',
            ]);
        }

        if ($result) {

            $apiMessage = PlanInfoFetchService::responseErrorMessage($result['response'] ?? null);

            return response()->json([
                'type' => 'error',
                'message' => $apiMessage ?: 'No offers found for this number.',
            ]);
        }

        return response()->json(array(

            'type' => 'error',

            'message' => "Unable to fetch offers. Check plan API settings and operator code."

        ));

        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to fetch offers. Please try again.',
            ]);
        }

    }



    private function rofferFallbackPlans(int $providerId, string $number, int $stateId): array
    {
        if ($stateId <= 0 || ! DB::table('states')->where('id', $stateId)->exists()) {
            $stateId = 0;
            $lookup = PlanInfoFetchService::fetchOperatorLookup($number);
            if ($lookup['ok'] ?? false) {
                $mapped = PlanInfoFetchService::mapHlrToPortal($lookup['api_id'] ?? null, $lookup['data'] ?? []);
                $stateId = (int) ($mapped['state']->id ?? 0);
            }
        }
        if ($stateId <= 0) {
            return [];
        }

        $plans = PlanInfoFetchService::fetchMobilePlans($providerId, $stateId);
        if (! ($plans['ok'] ?? false)) {
            return [];
        }

        return PlanInfoFetchService::realOfferRows(is_array($plans['data'] ?? null) ? $plans['data'] : []);
    }

    public function dthInfo(Request $post)

    {



        $rules = array(

            'provider_id' => 'required|numeric',

            'number' => 'required',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'type' => 'error',

                'message' => $error

            ));

        }

        try {

        $result = PlanInfoFetchService::fetchDthService('dth_customer', (int) $post->provider_id, (string) $post->number);

        if (empty($result['ok'])) {
            return response()->json([
                'type' => 'error',
                'message' => $result['message'] ?? 'Unable to fetch DTH info. Please try again.',
            ]);
        }

        return response()->json([

            'type' => 'success',

            'message' => 'Fatch Successfully',

            'data' => $result['data'] ?? []

        ]);

        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to fetch DTH info. Please try again.',
            ]);
        }

    }



    public function dthPlans(Request $post)
    {
        $rules = [
            'provider_id' => 'required|numeric',
        ];

        $validator = \Validator::make($post->all(), $rules);
        if ($validator->fails()) {
            $error = 'Please select DTH provider.';
            foreach ($validator->errors()->messages() as $value) {
                $error = $value[0];
                break;
            }

            return response()->json([
                'type' => 'error',
                'message' => $error,
            ]);
        }

        try {
            $result = PlanInfoFetchService::fetchDthPlans((int) $post->provider_id);
            if (empty($result['ok'])) {
                return response()->json([
                    'type' => 'error',
                    'message' => $result['message'] ?? 'Unable to fetch DTH plans. Please try again.',
                ]);
            }

            return response()->json([
                'type' => 'success',
                'message' => $result['message'] ?? 'Fatch Successfully',
                'data' => $result['data'] ?? [],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to fetch DTH plans. Please try again.',
            ]);
        }
    }





    public function dthHeavyRefresh(Request $post)

    {

        if (! $post->filled('provider_id')) {
            $post->merge([
                'provider_id' => $post->input('operator_id', $post->input('opid', $post->input('operator', $post->input('provider')))),
            ]);
        }
        if (! $post->filled('number')) {
            $post->merge([
                'number' => $post->input('vc_number', $post->input('vc', $post->input('vcno', $post->input('mobile', $post->input('dth_number', $post->input('customer_id')))))),
            ]);
        }
        $providerRaw = trim((string) $post->input('provider_id', ''));
        if ($providerRaw !== '' && ! ctype_digit($providerRaw)) {
            $dthQuery = DB::table('providers')
                ->where('service_id', 2)
                ->where('status', 1)
                ->where('provider_name', 'like', '%'.$providerRaw.'%');
            if (\Illuminate\Support\Facades\Schema::hasColumn('providers', 'deleted_at')) {
                $dthQuery = \helpers::constrainNotDeleted($dthQuery);
            }
            $providerId = (int) $dthQuery->orderByDesc('id')->value('id');
            if ($providerId > 0) {
                $post->merge(['provider_id' => $providerId]);
            }
        }

        $rules = array(

            'provider_id' => 'required|numeric',

            'number' => 'required',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'type' => 'error',

                'message' => $error

            ));

        }

        try {

        $result = PlanInfoFetchService::fetchDthService('dth_heavy_refresh', (int) $post->provider_id, (string) $post->number);

        if (empty($result['ok'])) {
            return response()->json([
                'type' => 'error',
                'message' => $result['message'] ?? 'Unable to refresh DTH info. Please try again.',
            ]);
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $payload = ($data !== [] && ! array_is_list($data)) ? $data : new \stdClass();

        return response()->json([
            'type' => 'success',
            'status' => 'success',
            'message' => $result['message'] ?? 'Heavy Refresh Successfully Completed',
            'data' => $payload,
            'RDATA' => $payload,
            'records' => $payload,
        ]);

        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to refresh DTH info. Please try again.',
            ]);
        }

    }



    public function RechargeCheckMobile(Request $post)

    {

        $rules = array(

            'number' => 'required|digits:10',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'type' => 'error',

                'message' => $error

            ));

        }

        try {

        $result = PlanInfoFetchService::fetchOperatorLookup((string) $post->number);

        if (empty($result['ok'])) {
            return response()->json([
                'type' => 'error',
                'message' => $result['message'] ?? 'Unable to fetch operator details. Please try again.',
            ]);
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $mapped = PlanInfoFetchService::mapHlrToPortal(isset($result['api_id']) ? (int) $result['api_id'] : null, $data);
        $apiState = trim((string) (PlanInfoFetchService::operatorStateText($data) ?? ''));

        if (!$mapped['provider'] || ($apiState === '' && !$mapped['state'])) {
            return response()->json([
                'type' => 'error',
                'message' => 'Provider or circle mapping not found. Contact admin.',
            ]);
        }

        $provider_data = $mapped['provider'];
        $state = $apiState !== ''
            ? PlanInfoFetchService::matchStateByCircleName($apiState)
            : $mapped['state'];
        $shownState = $apiState !== '' ? $apiState : (string) ($state->state_name ?? '');

        return response()->json([

            'type' => 'success',

            'message' => 'Get Successfully',

            'provider_id' => $provider_data->id,

            'provider_name' => $provider_data->provider_name,

            'provider_logo' => \helpers::providerLogoUrl($provider_data->provider_logo ?? ''),

            'state_id' => $state->id ?? 0,

            'state_name' => $shownState,

            'circle' => $shownState

        ]);

        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to check mobile number. Please try again.',
            ]);
        }

    }





    public function RechargeCheckPlanFatch(Request $post)

    {









        if (! $post->filled('provider_id')) {
            $post->merge([
                'provider_id' => $post->input('operator_id', $post->input('opid', $post->input('operator', $post->input('provider_name')))),
            ]);
        }

        $rules = array(

            'provider_id' => 'required',

            'state_id' => 'nullable',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json(array(

                'type' => 'error',

                'message' => $error

            ));

        }



        // $user = DB::table('users')->where('id',Session::get('user_id'))->first();

        // if($user->status != 1){

        //     return response()->json(array(

        //         'type' => 'error',  

        //         'message' => "Account Not Active.Contact To Admin"

        //     )); 

        // }

        try {

        $providerId = PlanInfoFetchService::resolveMobileProviderId(
            $post->input('provider_id'),
            (string) $post->input('provider_name', $post->input('operator', $post->input('operatorname', '')))
        );
        if ($providerId < 1) {
            $providerId = (int) $post->provider_id;
        }
        $serviceId = (int) DB::table('providers')->where('id', $providerId)->value('service_id');
        if ($serviceId === 2) {
            $result = PlanInfoFetchService::fetchDthPlans($providerId);

            return response()->json(PlanInfoFetchService::appPlanPayload($result));
        }

        $number = (string) ($post->number ?? $post->mobile ?? $post->mobile_number ?? '');
        $stateRaw = $post->input('state_id', $post->input('circle_id', $post->input('circle', $post->input('state'))));
        $stateId = PlanInfoFetchService::resolvePortalStateId($stateRaw, $number);
        if ($stateId < 1) {
            return response()->json([
                'type' => 'error',
                'status' => 'error',
                'message' => 'Please select circle/state.',
                'plans' => [],
                'data' => new \stdClass(),
                'RDATA' => new \stdClass(),
                'records' => new \stdClass(),
            ]);
        }

        $result = PlanInfoFetchService::fetchMobilePlans($providerId, $stateId);
        $payload = PlanInfoFetchService::appPlanPayload($result);
        if (($payload['type'] ?? '') !== 'success' && $number !== '') {
            $hlrState = PlanInfoFetchService::resolvePortalStateId('', $number);
            if ($hlrState > 0 && $hlrState !== $stateId) {
                $result = PlanInfoFetchService::fetchMobilePlans($providerId, $hlrState);
                $payload = PlanInfoFetchService::appPlanPayload($result);
            }
        }

        return response()->json($payload);

        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to fetch plans. Please try again.',
            ]);
        }

    }















}

