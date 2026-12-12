<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Services\ApiPartnerAccess;
use App\Services\ApiPartnerDocs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

class ApiSettingsController extends Controller
{
    private function denyForDistributionRoles()
    {
        if (in_array((int) Session::get('role_id'), [4, 5, 6], true)) {
            abort(403, 'You are not allowed to access API Configuration.');
        }
    }

    private function currentUser()
    {
        return DB::table('users')
            ->where('id', Session::get('user_id'))
            ->where('login_key', Session::get('login_key'))
            ->whereNotIn('role_id', [1, 2])
            ->first();
    }

    public function index()
    {
        $this->denyForDistributionRoles();

        $user = $this->currentUser();
        abort_unless($user, 403);
        ApiPartnerAccess::ensureColumns();
        \helpers::ensurePartnerWebhookColumns();
        $user = $this->currentUser();

        $company = user_company();
        $baseUrl = rtrim((string) request()->getSchemeAndHttpHost(), '/') . '/api/ApiPartner/V1';
        $providers = DB::table('providers as p')
            ->leftJoin('services as s', 's.id', '=', 'p.service_id')
            ->where('p.status', 1)
            ->where(function ($q) {
                $q->where('p.deleted_at', 0)->orWhereNull('p.deleted_at');
            })
            ->whereIn('p.service_id', [1, 2, 4])
            ->orderBy('s.service_name')
            ->orderBy('p.provider_name')
            ->get(['p.id', 'p.provider_name', 'p.service_id', 's.service_name']);

        $billProviders = DB::table('providers as p')
            ->leftJoin('services as s', 's.id', '=', 'p.service_id')
            ->where('p.status', 1)
            ->where(function ($q) {
                $q->where('p.deleted_at', 0)->orWhereNull('p.deleted_at');
            })
            ->whereNotIn('p.service_id', [1, 2, 4])
            ->orderBy('s.service_name')
            ->orderBy('p.provider_name')
            ->limit(200)
            ->get(['p.id', 'p.provider_name', 'p.service_id', 's.service_name']);

        return view('users.api-settings.index', [
            'company' => $company,
            'user' => $user,
            'baseUrl' => $baseUrl,
            'providers' => $providers,
            'billProviders' => $billProviders,
            'clientIp' => (string) \helpers::getIp(),
            'callbackLogs' => $this->recentCallbacks((int) $user->id),
            'complaintLogs' => $this->recentComplaints((int) $user->id),
            'rejectedIps' => $this->recentRejectedIps((int) $user->id),
            'apiStatus' => ApiPartnerAccess::status($user),
            'requestLogs' => ApiPartnerAccess::recentLogs((int) $user->id),
            'callbackDeliveries' => $this->recentCallbackDeliveries((int) $user->id),
        ]);
    }

    public function store(Request $request)
    {
        $this->denyForDistributionRoles();

        $user = $this->currentUser();
        abort_unless($user, 403);

        ApiPartnerAccess::ensureColumns();
        \helpers::ensurePartnerWebhookColumns();
        $enabled = (string) $request->input('api_enabled', '1');
        $mode = (string) $request->input('api_mode', 'production');
        if (! in_array($enabled, ['0', '1'], true) || ! in_array($mode, ['production', 'sandbox'], true)) {
            Session::flash('error', 'Not saved. API status or mode is invalid.');

            return redirect()->back()->withInput();
        }

        $data = [
            'callback_url' => trim((string) $request->input('callback_url', '')),
            'complaint_callback_url' => trim((string) $request->input('complaint_callback_url', '')),
            'ip_address' => trim((string) $request->input('ip_address', '')),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('users', 'api_enabled') && Schema::hasColumn('users', 'api_mode')) {
            $data['api_enabled'] = (int) $enabled;
            $data['api_mode'] = $mode;
        }
        if (Schema::hasColumn('users', 'callback_send_pending')) {
            $data['callback_send_pending'] = $request->input('callback_send_pending') === '1' ? 1 : 0;
        }

        if (in_array($data['ip_address'], ['1.1.1.1', '0.0.0.0'], true)) {
            $data['ip_address'] = '';
        }

        foreach (['callback_url', 'complaint_callback_url'] as $field) {
            if (strlen($data[$field]) > 255) {
                Session::flash('error', 'Not saved. '.$field.' is longer than 255 characters.');

                return redirect()->back()->withInput();
            }
            if ($data[$field] !== '' && ! preg_match('#^https?://#i', $data[$field])) {
                Session::flash('error', 'Not saved. '.$field.' must start with http:// or https://');

                return redirect()->back()->withInput();
            }
        }

        try {
            foreach ([
                'callback_url' => 'VARCHAR(255) NULL',
                'complaint_callback_url' => 'VARCHAR(255) NULL',
            ] as $column => $definition) {
                if (! Schema::hasColumn('users', $column)) {
                    DB::statement("ALTER TABLE `users` ADD COLUMN `{$column}` {$definition}");
                }
            }
            DB::table('users')->where('id', $user->id)->update($data);
        } catch (\Throwable $e) {
            Session::flash('error', 'API settings were not saved. '.$e->getMessage());

            return redirect()->back()->withInput();
        }

        Session::flash('success', 'API settings saved successfully.');

        return redirect()->back();
    }

    private function recentCallbacks(int $userId)
    {
        try {
            $select = ['id', 'order_id', 'request_order_id', 'number', 'total_amount', 'status', 'created_at'];
            foreach (['callback_status', 'api_partner_call_back_url', 'api_partner_callback_response'] as $column) {
                if (Schema::hasColumn('reports', $column)) {
                    $select[] = $column;
                }
            }

            return DB::table('reports')
                ->where('user_id', $userId)
                ->where('path', 'Api')
                ->orderByDesc('id')
                ->limit(25)
                ->get($select);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    private function recentComplaints(int $userId)
    {
        try {
            if (! Schema::hasTable('complaints')) {
                return collect();
            }
            $select = ['id', 'order_id', 'request_id', 'subject', 'status', 'created_at'];
            foreach (['callback_status', 'decision_remark', 'decision_date'] as $column) {
                if (Schema::hasColumn('complaints', $column)) {
                    $select[] = $column;
                }
            }

            return DB::table('complaints')
                ->where('user_id', $userId)
                ->where('path', 'Api')
                ->orderByDesc('id')
                ->limit(25)
                ->get($select);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    private function recentRejectedIps(int $userId)
    {
        try {
            if (! Schema::hasTable('api_ip_rejects')) {
                return collect();
            }

            return DB::table('api_ip_rejects')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(20)
                ->get(['ip_address', 'reason', 'created_at']);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    public function generateKey(Request $request)
    {
        $this->denyForDistributionRoles();

        $user = $this->currentUser();
        if (!$user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }

        $apiKey = Str::random(15) . rand(11111111, 9999999) . $user->id . Str::random(15);
        DB::table('users')->where('id', $user->id)->update([
            'api_key' => $apiKey,
            'updated_at' => now(),
        ]);

        return response()->json([
            'type' => 'success',
            'message' => 'API key generated successfully. The previous key has stopped working.',
            'api_key' => $apiKey,
        ]);
    }

    public function generateSecret(Request $request)
    {
        $this->denyForDistributionRoles();
        ApiPartnerAccess::ensureColumns();

        $user = $this->currentUser();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }

        $secret = Str::random(48);
        DB::table('users')->where('id', $user->id)->update([
            'api_secret_hash' => hash('sha256', $secret),
            'updated_at' => now(),
        ]);

        return response()->json([
            'type' => 'success',
            'message' => 'API secret generated. Copy it now. It will not be shown again. Every API call must send api_secret.',
            'api_secret' => $secret,
        ]);
    }

    public function clearSecret(Request $request)
    {
        $this->denyForDistributionRoles();
        ApiPartnerAccess::ensureColumns();

        $user = $this->currentUser();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }

        DB::table('users')->where('id', $user->id)->update([
            'api_secret_hash' => null,
            'updated_at' => now(),
        ]);

        return response()->json([
            'type' => 'success',
            'message' => 'API secret removed. Calls with the API key alone are allowed again.',
        ]);
    }

    public function sandboxTest(Request $request)
    {
        $this->denyForDistributionRoles();
        ApiPartnerAccess::ensureColumns();

        $user = $this->currentUser();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }

        $sample = Request::create('/api/ApiPartner/V1/Recharge', 'GET', [
            'api_key' => (string) ($user->api_key ?: 'TEST'),
            'number' => '9876543210',
            'amount' => '10',
            'provider_id' => '1',
            'service_id' => '1',
            'request_order_id' => 'TEST'.now()->format('YmdHis'),
        ]);
        $response = ApiPartnerAccess::sandboxResponse($sample, $user);
        $body = $response->getData(true);
        $body['account_mode'] = ApiPartnerAccess::sandbox($user) ? 'sandbox' : 'production';
        $body['note'] = ApiPartnerAccess::sandbox($user)
            ? 'Your account is in Sandbox. Live URL calls also skip the wallet.'
            : 'Your account is in Production. This button did not debit the wallet. Live URL calls still do.';

        return response()->json($body);
    }

    public function postman(Request $request)
    {
        $this->denyForDistributionRoles();
        abort_unless($this->currentUser(), 403);
        $baseUrl = rtrim((string) $request->getSchemeAndHttpHost(), '/').'/api/ApiPartner/V1';
        $json = json_encode(ApiPartnerDocs::postman($baseUrl), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            abort(500);
        }

        return response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="netcell-pay-api-v1.postman_collection.json"',
        ]);
    }

    public function generateWebhookSecret(Request $request)
    {
        $this->denyForDistributionRoles();
        \helpers::ensurePartnerWebhookColumns();
        $user = $this->currentUser();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }
        if (! Schema::hasColumn('users', 'webhook_secret')) {
            return response()->json(['type' => 'error', 'message' => 'Webhook secret was not saved.']);
        }
        $secret = Str::random(48);
        DB::table('users')->where('id', $user->id)->where('login_key', Session::get('login_key'))->update([
            'webhook_secret' => \Illuminate\Support\Facades\Crypt::encryptString($secret),
            'updated_at' => now(),
        ]);

        return response()->json([
            'type' => 'success',
            'message' => 'Webhook secret generated. Copy it now. It is sent only in the X-Webhook-Secret header. The callback URL parameters stay the same.',
            'webhook_secret' => $secret,
        ]);
    }

    public function clearWebhookSecret(Request $request)
    {
        $this->denyForDistributionRoles();
        \helpers::ensurePartnerWebhookColumns();
        $user = $this->currentUser();
        if (! $user || ! Schema::hasColumn('users', 'webhook_secret')) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }
        DB::table('users')->where('id', $user->id)->where('login_key', Session::get('login_key'))->update([
            'webhook_secret' => null,
            'updated_at' => now(),
        ]);

        return response()->json([
            'type' => 'success',
            'message' => 'Webhook secret removed. Callbacks continue without that header.',
        ]);
    }

    public function testWebhook(Request $request)
    {
        $this->denyForDistributionRoles();
        $user = $this->currentUser();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }
        $result = \helpers::sendPartnerTestCallback($user);

        return response()->json([
            'type' => $result['ok'] ? 'success' : 'error',
            'message' => $result['message'],
            'http_code' => $result['http_code'] ?? 0,
        ]);
    }

    public function retryCallback(Request $request)
    {
        $this->denyForDistributionRoles();
        \helpers::ensurePartnerWebhookColumns();
        $user = $this->currentUser();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'User not found.']);
        }
        $report = DB::table('reports')->where('id', (int) $request->input('id'))->where('user_id', $user->id)->first();
        if (! $report || ! \helpers::isApiPartnerPath($report->path ?? '')) {
            return response()->json(['type' => 'error', 'message' => 'Callback not found.']);
        }
        if (! in_array((string) $report->transaction_type, ['Recharge', 'Bill Pay', 'Bill Payment', 'Refund'], true)) {
            return response()->json(['type' => 'error', 'message' => 'This row is not a recharge callback.']);
        }
        if ((int) ($report->callback_status ?? 0) === 1 && \helpers::callbackEventName($report) !== 'pending') {
            return response()->json(['type' => 'success', 'message' => 'Callback was already delivered. It was not sent again.']);
        }
        $event = \helpers::callbackEventName($report);
        if ($event === 'pending' && (int) ($user->callback_send_pending ?? 0) !== 1) {
            return response()->json(['type' => 'error', 'message' => 'Pending callback is off. Turn it on and save before retrying.']);
        }
        if ($event === 'pending' && \helpers::callbackEventDelivered((int) $report->id, 'pending')) {
            return response()->json(['type' => 'success', 'message' => 'Pending callback was already delivered. It was not sent again.']);
        }
        try {
            if (Schema::hasTable('callback_deliveries')) {
                $last = DB::table('callback_deliveries')->where('report_id', $report->id)->orderByDesc('id')->value('created_at');
                if ($last && \Carbon\Carbon::parse($last)->gt(now()->subMinute())) {
                    return response()->json(['type' => 'error', 'message' => 'Wait one minute before retrying this callback.']);
                }
            }
        } catch (\Throwable $e) {
        }
        $ok = \helpers::sendApiPartnerRechargeCallback($report->id, false);

        return response()->json([
            'type' => $ok ? 'success' : 'error',
            'message' => $ok
                ? 'Callback resent. Wallet was not changed and no recharge was sent.'
                : 'Callback was not delivered. Wallet was not changed and no recharge was sent.',
        ]);
    }

    private function recentCallbackDeliveries(int $userId)
    {
        try {
            \helpers::ensurePartnerWebhookColumns();
            if (! Schema::hasTable('callback_deliveries')) {
                return collect();
            }

            return DB::table('callback_deliveries')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(30)
                ->get(['created_at', 'order_id', 'event', 'http_code', 'delivered', 'message']);
        } catch (\Throwable $e) {
            return collect();
        }
    }
}
