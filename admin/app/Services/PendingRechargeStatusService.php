<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PendingRechargeStatusService
{
    public static function ensureColumns(): void
    {
        try {
            if (Schema::hasTable('apis') && ! Schema::hasColumn('apis', 'status_check_url')) {
                DB::statement('ALTER TABLE `apis` ADD COLUMN `status_check_url` TEXT NULL');
            }
            if (Schema::hasTable('apis') && ! Schema::hasColumn('apis', 'status_check_method')) {
                DB::statement("ALTER TABLE `apis` ADD COLUMN `status_check_method` VARCHAR(8) NULL DEFAULT 'GET'");
            }
            if (Schema::hasTable('reports') && ! Schema::hasColumn('reports', 'status_checked_at')) {
                DB::statement('ALTER TABLE `reports` ADD COLUMN `status_checked_at` DATETIME NULL');
            }
        } catch (\Throwable $e) {
        }
    }

    public static function checkOne(int $id, bool $apply = true): array
    {
        self::ensureColumns();
        if ($id <= 0) {
            return ['ok' => false, 'id' => $id, 'message' => 'Invalid transaction'];
        }

        $pending = ['Pending', 'Under Process', 'Under Proces', 'Processing'];
        $report = DB::table('reports')->where('id', $id)->first();
        if (! $report || ! in_array((string) $report->status, $pending, true)) {
            return ['ok' => false, 'id' => $id, 'message' => 'Not pending'];
        }

        $api = DB::table('apis')->where('id', (int) $report->api_id)->first();
        if (! $api) {
            self::touchChecked($id);

            return ['ok' => false, 'id' => $id, 'message' => 'Status check URL is not set for this API'];
        }
        $statusUrl = trim((string) ($api->status_check_url ?? ''));
        $rechargeTemplate = trim((string) ($api->api_url ?? ''));
        if ($statusUrl === '' || $statusUrl === '0' || $statusUrl === $rechargeTemplate) {
            $derived = \Helper::realChargeDerivedUrl($api, 'GetRechargeStatus');
            if (is_string($derived) && $derived !== '') {
                $statusUrl = $derived;
            }
        }
        if (! $api || $statusUrl === '') {
            $logged = self::successFromLatestLog($report, $api);
            if ($logged !== null) {
                if (! $apply) {
                    return ['ok' => true, 'id' => $id, 'status' => 'Success', 'message' => 'Supplier log already says Success'];
                }

                return self::applyMappedStatus($id, $api ?? (object) ['operator_id_value' => '', 'id' => 0], $logged, 'Success');
            }
            self::touchChecked($id);

            return ['ok' => false, 'id' => $id, 'message' => 'Status check URL is not set for this API'];
        }
        if ($rechargeTemplate !== '' && $statusUrl === $rechargeTemplate) {
            self::touchChecked($id);

            return ['ok' => false, 'id' => $id, 'message' => 'Status URL matches the recharge URL, so it was not called'];
        }

        $providerCode = '';
        $stateCode = '';
        try {
            $providerCode = (string) \Helper::ApiProviderCode((int) $api->id, (int) $report->provider_id);
            $stateCode = (string) \Helper::ApiStateCode((int) $api->id, (int) ($report->state_id ?? 0));
        } catch (\Throwable $e) {
        }

        $url = \Helper::applyApiUrlPlaceholders($statusUrl, $api, $report, $providerCode, $stateCode);
        $rechargeUrl = \Helper::applyApiUrlPlaceholders((string) ($api->api_url ?? ''), $api, $report, $providerCode, $stateCode);
        if ($rechargeUrl !== '' && $url === $rechargeUrl) {
            self::touchChecked($id);

            return ['ok' => false, 'id' => $id, 'message' => 'Status URL matches the recharge URL, so it was not called'];
        }

        $method = strtoupper(trim((string) ($api->status_check_method ?? 'GET')));
        if (! in_array($method, ['GET', 'POST'], true)) {
            $method = 'GET';
        }

        self::touchChecked($id);
        $result = \Helper::curl($url, $method, '', [], 'yes', 'StatusCheck', (string) ($report->order_id ?: $id));
        $body = (string) ($result['response'] ?? '');
        $data = $body !== '' ? \Helper::supplierPayload($body) : [];
        if ($data === []) {
            $logged = self::successFromLatestLog($report, $api);
            if ($logged !== null) {
                if (! $apply) {
                    return ['ok' => true, 'id' => $id, 'status' => 'Success', 'message' => 'Supplier log already says Success'];
                }

                return self::applyMappedStatus($id, $api, $logged, 'Success');
            }
            $why = ($body === '' || ! empty($result['error']))
                ? 'Status API did not respond. Order left pending.'
                : 'Status response was not JSON or XML. Order left pending.';

            return ['ok' => false, 'id' => $id, 'message' => $why];
        }

        $actual = \Helper::apiArrayGet($data, $api->status_value ?? '');
        if ($actual === null) {
            $actual = \Helper::apiArrayGet($data, strtolower((string) ($api->status_value ?? '')));
        }
        if ($actual === null && isset($data['Response']) && ! is_array($data['Response'])) {
            $actual = $data['Response'];
        }
        if ($actual === null && isset($data['status']) && ! is_array($data['status'])) {
            $actual = $data['status'];
        }
        $remark = strtolower(trim((string) ($data['remark'] ?? $data['message'] ?? $data['Message'] ?? $data['response'] ?? '')));
        $notFound = preg_match('/not found|invalid req|no record|no transaction|does not exist|no recharge/', $remark) === 1;
        $duplicateOnly = preg_match('/duplicate\s*request/', $remark) === 1;
        $decision = \Helper::realChargeStatusDecision($api, $report, $data, $actual);
        $mapped = $decision ?? \Helper::mapApiLiveStatus($api, $actual, $data);
        if (\Helper::isMroboticsPayload($data)) {
            $robo = \Helper::mroboticsOutcome($data);
            if ($robo && ! $robo['session'] && $robo['status'] === 'Success') {
                $mapped = 'Success';
            } elseif ($robo && $robo['final_failure']) {
                $mapped = 'Failed';
            }
        }
        if ($notFound) {
            $mapped = ($mapped === 'Failed') ? 'Failed' : 'Pending';
        } elseif (self::payloadSaysSuccess($data, $api)) {
            $mapped = 'Success';
        }
        if (($mapped === null || $mapped === 'Pending') && ! self::payloadSaysFailed($data)) {
            $logged = self::successFromLatestLog($report, $api);
            if ($logged !== null) {
                $data = $logged;
                $mapped = 'Success';
            }
        }
        if ($mapped === null || $mapped === 'Pending') {
            $shown = trim(strip_tags((string) ($actual ?? '')));
            $shown = trim((string) preg_replace('/\s+/', ' ', $shown));
            if ($shown === '') {
                $shown = 'pending';
            }
            if (strlen($shown) > 80) {
                $shown = substr($shown, 0, 80);
            }

            return [
                'ok' => true,
                'id' => $id,
                'status' => 'Pending',
                'not_found' => $notFound,
                'duplicate_only' => $duplicateOnly,
                'message' => 'Supplier status: '.$shown,
            ];
        }

        if (! $apply) {
            return [
                'ok' => true,
                'id' => $id,
                'status' => $mapped === 'Success' ? 'Success' : 'Failed',
                'not_found' => $notFound,
                'duplicate_only' => $duplicateOnly,
                'message' => $mapped === 'Success' ? 'Supplier status is Success' : 'Supplier status is Failed',
            ];
        }

        return self::applyMappedStatus($id, $api, $data, $mapped);
    }

    private static function applyMappedStatus(int $id, object $api, array $data, string $mapped): array
    {
        $pending = ['Pending', 'Under Process', 'Under Proces', 'Processing'];
        try {
            DB::beginTransaction();
            $report = DB::table('reports')->where('id', $id)->lockForUpdate()->first();
            if (! $report || ! in_array((string) $report->status, $pending, true)) {
                DB::commit();

                return ['ok' => false, 'id' => $id, 'message' => 'Status changed before the check finished'];
            }

            if ($mapped !== 'Success' && self::backupStillOpen($report)) {
                DB::table('reports')->where('id', $id)->update([
                    'status_checked_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
                DB::commit();

                return self::sendUnusedBackup($id);
            }

            $opId = \Helper::sanitizeOperatorId(\Helper::apiArrayGet($data, $api->operator_id_value ?? '') ?? '');
            if ($opId === '') {
                $opId = \Helper::sanitizeOperatorId($data['field1'] ?? $data['opid'] ?? $data['operatorRef'] ?? $data['txnId'] ?? $data['txid'] ?? '');
            }
            $msg = trim((string) ($data['remark'] ?? $data['Message'] ?? $data['message'] ?? ''));
            $status = $mapped === 'Success' ? 'Success' : 'Failed';
            $update = [
                'status' => $status,
                'remark' => 'Status check: '.$status.($msg !== '' ? ' - '.$msg : ''),
                'updated_at' => Carbon::now(),
                'status_checked_at' => Carbon::now(),
            ];
            if ($opId !== '') {
                $update['operator_id'] = $opId;
            }
            if (Schema::hasColumn('reports', 'callback_status') && strcasecmp((string) ($report->path ?? ''), 'Api') === 0) {
                $update['callback_status'] = 0;
            }
            $circleId = \Helper::supplierCircleStateId($data, $api);
            if ($circleId > 0 && ! \Helper::keepOperatorFetchCircle($report)) {
                $update['state_id'] = $circleId;
            }
            $update = \Helper::realRoboIdPatch($update, $data, $report, $api);
            $columns = array_flip(Schema::getColumnListing('reports'));
            DB::table('reports')->where('id', $id)->whereIn('status', $pending)->update(array_intersect_key($update, $columns));
            if ($mapped !== 'Success') {
                self::refundReport($id, 'Status check refund');
            }
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $x) {
            }

            return ['ok' => false, 'id' => $id, 'message' => 'Could not save status. Wallet was not changed.'];
        }

        try {
            if ($mapped === 'Success') {
                $hasCommission = DB::table('reports')
                    ->where('parent__Id', $id)
                    ->where('transaction_type', 'Commission')
                    ->exists();
                if (! $hasCommission) {
                    \Helper::SetCommission($id);
                }
            }
            \Helper::sendApiPartnerRechargeCallback($id);
        } catch (\Throwable $e) {
        }

        return [
            'ok' => true,
            'id' => $id,
            'status' => $mapped === 'Success' ? 'Success' : 'Failed',
            'message' => $mapped === 'Success'
                ? 'Marked Success from supplier status'
                : 'Marked Failed and refunded from supplier status',
        ];
    }

    public static function payloadSaysSuccess(array $data, object $api): bool
    {
        $statusNames = [
            'status', 'txnstatus', 'transstatus', 'transactionstatus', 'rechargestatus',
            'trstatus', 'responsestatus', 'statuscode', 'resstatus',
        ];
        $messageNames = ['message', 'msg', 'remark'];
        $sawSuccess = false;
        $messageSuccess = false;
        $statusBlocks = false;
        foreach (self::statusCandidates($data) as $item) {
            $value = $item['value'];
            $word = strtoupper(trim($value));
            $isWord = in_array($word, ['SUCCESS', 'SUCCESSFUL', 'SUCCESSFULL'], true)
                || \Helper::apiValueMatches($value, $api->success_value ?? '');
            $messageHit = $isWord || (
                preg_match('/\bsuccess(?:ful|full)?\b/i', $value) === 1
                && preg_match('/\b(not|un)\s*success|\bfail|\bpending\b/i', $value) !== 1
            );
            if (in_array($item['name'], $statusNames, true)) {
                if ($isWord) {
                    $sawSuccess = true;
                } elseif (in_array($word, ['PENDING', 'PROCESS', 'PROCESSING', 'FAILED', 'FAILURE', 'FAIL', '0', '2', '3'], true) && ! $isWord) {
                    $statusBlocks = true;
                }
            } elseif (in_array($item['name'], $messageNames, true) && $messageHit) {
                $messageSuccess = true;
            }
        }

        return $sawSuccess || ($messageSuccess && ! $statusBlocks);
    }

    public static function payloadSaysFailed(array $data): bool
    {
        foreach (self::statusCandidates($data) as $item) {
            $word = strtoupper(trim($item['value']));
            if (in_array($word, ['FAILED', 'FAILURE', 'FAIL', 'REFUNDED', 'REFUND'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function successFromLatestLog(object $report, ?object $api): ?array
    {
        $orderId = trim((string) ($report->order_id ?? ''));
        if ($orderId === '' || ! Schema::hasTable('apilogs') || ! $api) {
            return null;
        }
        try {
            $rows = DB::table('apilogs')
                ->where('txnid', $orderId)
                ->whereNotIn('modal', ['StatusCheck', 'MROBOTICS_SESSION', 'notification-error'])
                ->orderByDesc('id')
                ->limit(8)
                ->get(['response']);
        } catch (\Throwable $e) {
            return null;
        }
        foreach ($rows as $row) {
            $body = trim((string) ($row->response ?? ''));
            if ($body === '' || str_starts_with($body, '{"curl_error"')) {
                continue;
            }
            $payload = \Helper::supplierPayload($body);
            if ($payload === [] && preg_match('/\bSuccess(?:ful|full)?\b/i', $body) === 1 && preg_match('/\b(fail|pending)\b/i', $body) !== 1 && strlen($body) < 400 && ! str_contains($body, '<')) {
                $payload = ['status' => 'Success'];
            }
            if ($payload !== [] && self::payloadSaysSuccess($payload, $api) && ! self::payloadSaysFailed($payload)) {
                return $payload;
            }
        }

        return null;
    }

    /** @return list<array{name:string,value:string}> */
    private static function statusCandidates(array $data): array
    {
        $names = [
            'status', 'txnstatus', 'transstatus', 'transactionstatus', 'rechargestatus',
            'trstatus', 'responsestatus', 'statuscode', 'resstatus', 'message', 'msg', 'remark',
        ];
        $found = [];
        $walk = function ($node, int $depth) use (&$walk, &$found, $names): void {
            if ($depth > 4 || ! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $walk($value, $depth + 1);
                    continue;
                }
                if (! is_scalar($value)) {
                    continue;
                }
                $name = strtolower(preg_replace('/[^a-z]/', '', (string) $key) ?? '');
                if (! in_array($name, $names, true)) {
                    continue;
                }
                $text = trim((string) $value);
                if ($text === '') {
                    continue;
                }
                $found[] = ['name' => $name, 'value' => $text];
            }
        };
        $walk($data, 0);

        return $found;
    }

    public static function refundReport(int $reportId, string $remark): bool
    {
        $report = DB::table('reports')->where('id', $reportId)->first();
        if (! $report) {
            return false;
        }

        $refundCount = DB::table('reports')
            ->where('order_id', $report->order_id)
            ->where('transaction_type', 'Refund')
            ->where('status', 'Success')
            ->count();
        $reverseCount = DB::table('reports')
            ->where('order_id', $report->order_id)
            ->where('transaction_type', 'Refund Reverse')
            ->where('status', 'Success')
            ->count();
        if ($refundCount > $reverseCount) {
            return false;
        }

        $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
        if (! $user) {
            throw new \RuntimeException('Retailer wallet was not found');
        }

        $amount = (float) $report->amount;
        $opening = (float) $user->wallet_balance;
        DB::table('users')->where('id', $user->id)->increment('wallet_balance', $amount);
        $closing = (float) DB::table('users')->where('id', $user->id)->value('wallet_balance');

        $row = [
            'user_id' => $user->id,
            'parent__Id' => $report->id,
            'order_id' => $report->order_id,
            'number' => $report->number,
            'amount' => $report->amount,
            'total_amount' => $report->total_amount,
            'admin_commission' => $report->admin_commission ?? 0,
            'api_commission' => $report->api_commission ?? 0,
            'commission' => $report->commission ?? 0,
            'fund_type' => 'Credit',
            'transaction_type' => 'Refund',
            'provider_id' => $report->provider_id,
            'service_id' => $report->service_id,
            'api_id' => $report->api_id,
            'remark' => $remark.' For Rs. '.$report->total_amount.' Number '.$report->number,
            'status' => 'Success',
            'path' => $report->path,
            'ip_address' => $report->ip_address,
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'transaction_date' => Carbon::now()->format('Y-m-d H:i:s').':'.rand(111, 999),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ];
        $columns = array_flip(Schema::getColumnListing('reports'));
        DB::table('reports')->insert(array_intersect_key($row, $columns));

        return true;
    }

    private static function touchChecked(int $id): void
    {
        try {
            $payload = ['updated_at' => Carbon::now()];
            if (Schema::hasColumn('reports', 'status_checked_at')) {
                $payload['status_checked_at'] = Carbon::now();
            }
            DB::table('reports')->where('id', $id)->update($payload);
        } catch (\Throwable $e) {
        }
    }

    private static function sendUnusedBackup(int $id): array
    {
        $pending = ['Pending', 'Under Process', 'Under Proces', 'Processing'];
        $report = DB::table('reports')->where('id', $id)->first();
        if (! $report || ! in_array((string) $report->status, $pending, true)) {
            return ['ok' => false, 'id' => $id, 'message' => 'Status changed before the backup API was sent'];
        }
        if (! self::backupStillOpen($report)) {
            return ['ok' => true, 'id' => $id, 'status' => 'Pending', 'message' => 'Backup API is no longer waiting'];
        }

        $created = strtotime((string) ($report->created_at ?? '')) ?: 0;
        if ($created > 0 && (time() - $created) < 90) {
            return ['ok' => true, 'id' => $id, 'status' => 'Pending', 'message' => 'Primary API failed. Backup will be sent after the first recharge finishes.'];
        }

        $currentApi = DB::table('apis')->where('id', (int) $report->api_id)->first();
        if ($currentApi && \Helper::isMroboticsApi($currentApi, (string) ($currentApi->api_url ?? ''))) {
            return ['ok' => true, 'id' => $id, 'status' => 'Pending', 'message' => 'MRobotics failed. Backup was not sent automatically.'];
        }

        $lock = null;
        try {
            $lock = Cache::lock('recharge-backup-'.$id, 120);
            if (! $lock->get()) {
                return ['ok' => true, 'id' => $id, 'status' => 'Pending', 'message' => 'Backup API send is already running'];
            }
        } catch (\Throwable $e) {
            $lock = null;
        }

        try {
            $report = DB::table('reports')->where('id', $id)->first();
            if (! $report || ! in_array((string) $report->status, $pending, true) || ! self::backupStillOpen($report)) {
                return ['ok' => false, 'id' => $id, 'message' => 'Status changed before the backup API was sent'];
            }

            foreach (self::unusedBackupApiIds($report) as $apiId) {
                $api = DB::table('apis')->where('id', $apiId)->first();
                if (! $api || (string) ($api->status ?? '') !== '1') {
                    continue;
                }
                if (self::backupAlreadyCalled((string) $report->order_id, $api)) {
                    DB::table('reports')->where('id', $id)->whereIn('status', $pending)->update([
                        'api_id' => $apiId,
                        'status' => 'Pending',
                        'remark' => 'Backup API was already called. Status check will follow that API.',
                        'updated_at' => Carbon::now(),
                    ]);

                    return ['ok' => true, 'id' => $id, 'status' => 'Pending', 'message' => 'Backup API was already called. Order left pending.'];
                }

                $sent = self::callBackupApi($report, $api);
                if (($sent['status'] ?? '') === 'Success') {
                    return $sent;
                }
                if (($sent['status'] ?? '') === 'Pending') {
                    return $sent;
                }
                $report = DB::table('reports')->where('id', $id)->first() ?: $report;
            }

            return self::failAfterBackup($id);
        } finally {
            if ($lock) {
                try {
                    $lock->release();
                } catch (\Throwable $e) {
                }
            }
        }
    }

    private static function unusedBackupApiIds(object $report): array
    {
        $provider = DB::table('providers')->where('id', (int) ($report->provider_id ?? 0))->first();
        if (! $provider) {
            return [];
        }
        $chain = array_values(array_unique(array_filter([
            (int) ($provider->api_id ?? 0),
            (int) ($provider->backup_api_id ?? 0),
            (int) ($provider->backup_api2_id ?? 0),
            (int) ($provider->backup_api3_id ?? 0),
        ], fn ($apiId) => $apiId > 0)));
        $current = (int) ($report->api_id ?? 0);
        $pos = array_search($current, $chain, true);
        if ($pos === false) {
            return $chain;
        }

        return array_slice($chain, $pos + 1);
    }

    private static function backupAlreadyCalled(string $orderId, object $api): bool
    {
        if ($orderId === '' || ! Schema::hasTable('apilogs')) {
            return false;
        }
        $parts = parse_url((string) ($api->api_url ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if ($host === '') {
            return false;
        }
        $query = DB::table('apilogs')
            ->where('txnid', $orderId)
            ->whereIn('modal', ['Recharge', 'RESEND', 'REHIT', 'Bill Pay', 'Bill Payment'])
            ->where('url', 'like', '%'.$host.'%');
        if ($path !== '' && $path !== '/') {
            $query->where('url', 'like', '%'.$path.'%');
        }

        return $query->exists();
    }

    private static function callBackupApi(object $report, object $api): array
    {
        $pending = ['Pending', 'Under Process', 'Under Proces', 'Processing'];
        $providerCode = '';
        $stateCode = '';
        try {
            $providerCode = (string) \Helper::ApiProviderCode((int) $api->id, (int) $report->provider_id);
            $stateCode = (string) \Helper::ApiStateCode((int) $api->id, (int) ($report->state_id ?? 0));
        } catch (\Throwable $e) {
        }
        $template = trim((string) ($api->api_url ?? ''));
        $url = \Helper::applyApiUrlPlaceholders($template, $api, $report, $providerCode, $stateCode);
        if ($template === '' || preg_match('/\{[A-Z0-9_]+\}/', $url) || str_contains(strtolower($url), 'apipartner')) {
            return ['ok' => true, 'id' => (int) $report->id, 'status' => 'Failed', 'message' => 'Backup API URL is not ready'];
        }

        $method = strtoupper(trim((string) ($api->api_method ?: 'GET')));
        $result = \Helper::curl($url, $method, '', [], 'yes', 'Recharge', (string) $report->order_id);
        $body = (string) ($result['response'] ?? '');
        $data = $body !== '' ? \Helper::supplierPayload($body) : [];
        $mapped = 'Pending';
        if ($data !== []) {
            $actual = \Helper::apiArrayGet($data, $api->status_value ?? '');
            $decision = \Helper::realChargeStatusDecision($api, $report, $data, $actual);
            $mapped = $decision ?? \Helper::mapApiLiveStatus($api, $actual, $data) ?? 'Pending';
            if (\Helper::isRealChargeApi($api, $url)) {
                $forced = \Helper::mapRealChargeStatus($actual);
                if ($forced !== null) {
                    $mapped = $forced;
                }
            }
            if (self::payloadSaysSuccess($data, $api)) {
                $mapped = 'Success';
            }
        } elseif ($body === '' || ! empty($result['error']) || (int) ($result['code'] ?? 0) >= 500) {
            $mapped = 'Failed';
        }
        if (! in_array($mapped, ['Success', 'Failed', 'Pending'], true)) {
            $mapped = 'Pending';
        }

        $update = [
            'api_id' => (int) $api->id,
            'status' => $mapped === 'Failed' ? 'Pending' : $mapped,
            'remark' => 'Backup API '.($api->api_name ?? $api->id).' returned '.$mapped,
            'updated_at' => Carbon::now(),
            'status_checked_at' => Carbon::now(),
        ];
        DB::table('reports')->where('id', $report->id)->whereIn('status', $pending)->update($update);

        if ($mapped === 'Success') {
            try {
                $hasCommission = DB::table('reports')
                    ->where('parent__Id', $report->id)
                    ->where('transaction_type', 'Commission')
                    ->exists();
                if (! $hasCommission) {
                    \Helper::SetCommission($report->id);
                }
                \Helper::sendApiPartnerRechargeCallback((int) $report->id);
            } catch (\Throwable $e) {
            }
        }

        return [
            'ok' => true,
            'id' => (int) $report->id,
            'status' => $mapped === 'Failed' ? 'Failed' : $mapped,
            'message' => $mapped === 'Success'
                ? 'Primary API failed. Backup API marked Success.'
                : ($mapped === 'Pending'
                    ? 'Primary API failed. Backup API is Pending.'
                    : 'Backup API failed'),
        ];
    }

    private static function failAfterBackup(int $id): array
    {
        $pending = ['Pending', 'Under Process', 'Under Proces', 'Processing'];
        try {
            DB::beginTransaction();
            $report = DB::table('reports')->where('id', $id)->lockForUpdate()->first();
            if (! $report || ! in_array((string) $report->status, $pending, true)) {
                DB::commit();

                return ['ok' => false, 'id' => $id, 'message' => 'Status changed before the backup failure was saved'];
            }
            DB::table('reports')->where('id', $id)->whereIn('status', $pending)->update([
                'status' => 'Failed',
                'remark' => 'Status check: Failed after backup API',
                'updated_at' => Carbon::now(),
                'status_checked_at' => Carbon::now(),
            ]);
            self::refundReport($id, 'Status check refund');
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $x) {
            }

            return ['ok' => false, 'id' => $id, 'message' => 'Could not save backup failure. Wallet was not changed.'];
        }

        try {
            \Helper::sendApiPartnerRechargeCallback($id);
        } catch (\Throwable $e) {
        }

        return ['ok' => true, 'id' => $id, 'status' => 'Failed', 'message' => 'Primary and backup API failed. Wallet refunded.'];
    }

    private static function backupStillOpen(object $report): bool
    {
        $status = (string) ($report->status ?? '');
        if (! in_array($status, ['Pending', 'Under Process', 'Under Proces', 'Processing'], true)) {
            return false;
        }
        $provider = DB::table('providers')->where('id', (int) ($report->provider_id ?? 0))->first();
        if (! $provider) {
            return false;
        }
        $chain = array_values(array_unique(array_filter([
            (int) ($provider->api_id ?? 0),
            (int) ($provider->backup_api_id ?? 0),
            (int) ($provider->backup_api2_id ?? 0),
            (int) ($provider->backup_api3_id ?? 0),
        ], fn ($id) => $id > 0)));
        $current = (int) ($report->api_id ?? 0);
        $pos = array_search($current, $chain, true);
        if ($pos === false) {
            return count($chain) > 0;
        }

        return $pos < count($chain) - 1;
    }
}
