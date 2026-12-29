<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ProcessRecharge implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = [30, 60, 120];

    public $api_id;
    public $provider_id;
    public $report_id;
    public $service;

    public function __construct($api_id, $provider_id, $report_id, $service = 'Recharge')
    {
        $this->api_id = $api_id;
        $this->provider_id = $provider_id;
        $this->report_id = $report_id;
        $this->service = $service;
    }

    public function handle()
    {
        @set_time_limit(120);
        @ignore_user_abort(true);

        try {
            $report = DB::table('reports')->where('id', $this->report_id)->first();
            if (!$report) {
                return;
            }

            if (!in_array($report->status, ['Pending', 'Under Process', 'Under Proces', 'Processing'], true)) {
                return;
            }

            if (!empty($report->request_order_id)) {
                $existing = DB::table('reports')
                    ->where('request_order_id', $report->request_order_id)
                    ->where('id', '!=', $report->id)
                    ->whereIn('status', ['Success', 'Failed', 'Refunded', 'Transferred'])
                    ->first();

                if ($existing) {
                    DB::table('reports')->where('id', $report->id)->update([
                        'status' => $existing->status,
                        'operator_id' => $existing->operator_id,
                        'api_operator_id' => $existing->api_operator_id ?? '',
                        'remark' => $existing->remark,
                        'callback_status' => $existing->callback_status ?? 1,
                        'updated_at' => Carbon::now(),
                    ]);
                    // Duplicate race: this row was also debited — settle wallet/commission.
                    try {
                        $copied = strcasecmp((string) $existing->status, 'Success') === 0;
                        if ($copied) {
                            $hasCommission = DB::table('reports')
                                ->where('parent__Id', $report->id)
                                ->where('transaction_type', 'Commission')
                                ->exists();
                            if (! $hasCommission) {
                                \helpers::SetCommission($report->id);
                            }
                            \helpers::sendApiPartnerRechargeCallback($report->id);
                        } elseif (in_array((string) $existing->status, ['Failed', 'Refunded'], true)) {
                            \helpers::refund_row($report->id);
                            \helpers::sendApiPartnerRechargeCallback($report->id);
                        }
                    } catch (\Throwable $e) {
                    }

                    return;
                }
            }

            if (! empty($report->order_id)) {
                $sameOrder = DB::table('reports')
                    ->where('order_id', $report->order_id)
                    ->where('id', '!=', $report->id)
                    ->where('transaction_type', 'Recharge')
                    ->where('id', '<', $report->id)
                    ->orderBy('id')
                    ->first();
                if ($sameOrder) {
                    DB::table('reports')->where('id', $report->id)->update([
                        'status' => 'Failed',
                        'remark' => 'Duplicate order '.$report->order_id.' was not sent to the provider again.',
                        'updated_at' => Carbon::now(),
                    ]);
                    try {
                        \helpers::refund_row($report->id);
                    } catch (\Throwable $e) {
                    }

                    return;
                }
            }

            $storedEarly = \helpers::mroboticsStoredResponse((string) ($report->order_id ?? ''));
            if ($storedEarly !== '') {
                $early = \helpers::mroboticsOutcome(\helpers::supplierPayload($storedEarly));
                if ($early && $early['session']) {
                    $hold = [
                        'status' => 'Pending',
                        'remark' => \helpers::mroboticsRemark('MRobotics session expired. Contact MRobotics to login again.', $early),
                        'updated_at' => Carbon::now(),
                    ];
                    if ($early['provider_txn'] !== '') {
                        $hold['operator_id'] = \helpers::sanitizeOperatorId($early['provider_txn']);
                    }
                    DB::table('reports')->where('id', $report->id)->update(\helpers::safeReportApiUpdate($hold));
                    \helpers::alertMroboticsSession($report, $early['reason']);

                    return;
                }
            }

            if ($report->status === 'Pending') {
                DB::table('reports')->where('id', $report->id)->update([
                    'status' => 'Under Process',
                    'updated_at' => Carbon::now(),
                ]);
            }

            $report = DB::table('reports')->where('id', $this->report_id)->first();

            $provider = DB::table('providers')->where('id', $this->provider_id)->first();
            if (!$provider) {
                $this->failAndRefund('Provider not found for recharge.');

                return;
            }

            $api_ids_to_try = array_values(array_unique(array_filter([
                (int) $this->api_id,
                (int) ($provider->backup_api_id ?? 0),
                (int) ($provider->backup_api2_id ?? 0),
                (int) ($provider->backup_api3_id ?? 0),
            ], fn ($id) => $id > 0)));

            $final_result = null;
            foreach ($api_ids_to_try as $index => $try_api_id) {
                $api_details = DB::table('apis')->where('id', $try_api_id)->first();
                if (!$api_details || $api_details->status != '1') {
                    continue;
                }

                $provider_code = \helpers::ApiProviderCode($try_api_id, $this->provider_id);
                $state_code = \helpers::ApiStateCode($try_api_id, $report->state_id);
                if (\helpers::isMroboticsApi($api_details, (string) ($api_details->api_url ?? ''))
                    && ($state_code === 0 || $state_code === '0' || $state_code === '' || $state_code === null)) {
                    $circleName = DB::table('states')->where('id', (int) $report->state_id)->value('state_name');
                    if (is_string($circleName) && trim($circleName) !== '') {
                        $state_code = trim($circleName);
                    }
                }

                $url = \helpers::applyApiUrlPlaceholders(
                    (string) $api_details->api_url,
                    $api_details,
                    $report,
                    $provider_code,
                    $state_code
                );

                // Never call our own ApiPartner recharge as a supplier — that would
                // create/debit under the API-key user (API Partner name), not the retailer.
                if ($this->isSelfApiPartnerUrl($url)) {
                    continue;
                }

                // Use configured method. Netcellin transaction-request rejects GET
                // ("Invalid request method") and accepts POST with query-string URL.
                $method = strtoupper(trim($api_details->api_method ?: 'GET'));
                $header = [];
                $parameters = '';
                $mroboticsCall = \helpers::mroboticsRechargeCall($api_details, $url, $report, $provider_code, $method);
                if ($mroboticsCall) {
                    $url = $mroboticsCall['url'];
                    $method = $mroboticsCall['method'];
                    $parameters = $mroboticsCall['parameters'];
                    $header = $mroboticsCall['header'];
                }

                $logFlag = 'yes';
                $isMrobotics = \helpers::isMroboticsApi($api_details, $url);
                $stored = $isMrobotics ? \helpers::mroboticsStoredResponse((string) $report->order_id) : '';
                $sendLock = null;
                if ($stored !== '') {
                    $result = ['response' => $stored, 'error' => '', 'code' => 200];
                } elseif ($isMrobotics && \helpers::mroboticsRequestAlreadyLogged((string) $report->order_id)) {
                    $final_result = [
                        'status' => 'Pending',
                        'operator_id' => (string) ($report->operator_id ?? ''),
                        'remark' => 'MRobotics was already called for this order. It was not sent again.',
                    ];
                    DB::table('reports')->where('id', $this->report_id)->update(\helpers::safeReportApiUpdate(array_merge([
                        'api_id' => $try_api_id,
                        'updated_at' => Carbon::now(),
                    ], $final_result)));
                    break;
                } else {
                    if ($isMrobotics) {
                        try {
                            $sendLock = \Illuminate\Support\Facades\Cache::lock('mrobotics-send-'.(int) $report->id, 120);
                            if (! $sendLock->get()) {
                                $final_result = [
                                    'status' => 'Pending',
                                    'operator_id' => (string) ($report->operator_id ?? ''),
                                    'remark' => 'MRobotics request is already running. It was not sent again.',
                                ];
                                DB::table('reports')->where('id', $this->report_id)->update(\helpers::safeReportApiUpdate(array_merge([
                                    'api_id' => $try_api_id,
                                    'updated_at' => Carbon::now(),
                                ], $final_result)));
                                break;
                            }
                            $stored = \helpers::mroboticsStoredResponse((string) $report->order_id);
                        } catch (\Throwable $e) {
                            $sendLock = null;
                        }
                    }
                    if ($stored !== '') {
                        $result = ['response' => $stored, 'error' => '', 'code' => 200];
                    } else {
                        $result = \helpers::curl($url, $method, $parameters, $header, $logFlag, $this->service, $report->order_id);
                    }
                    if ($sendLock) {
                        try {
                            $sendLock->release();
                        } catch (\Throwable $e) {
                        }
                    }
                }

                // Transient error → try next backup API (do not abort the whole failover chain).
                if ((empty($result['response']) && !empty($result['error'])) || empty($result['response']) || (isset($result['code']) && $result['code'] >= 500)) {
                    if ($isMrobotics) {
                        $final_result = [
                            'status' => 'Pending',
                            'operator_id' => '',
                            'remark' => 'MRobotics did not confirm this recharge. It was not sent again.',
                        ];
                        DB::table('reports')->where('id', $this->report_id)->update(\helpers::safeReportApiUpdate(array_merge([
                            'api_id' => $try_api_id,
                            'updated_at' => Carbon::now(),
                        ], $final_result)));
                        break;
                    }
                    if ($this->laterApiRemains($api_ids_to_try, $index)) {
                        continue;
                    }
                    $final_result = [
                        'status' => 'Failed',
                        'operator_id' => '',
                        'remark' => $this->service.' Failed (API error: '.($result['error'] ?? 'empty response').') For Rs. '.$report->total_amount.' Number '.$report->number,
                    ];
                    DB::table('reports')->where('id', $this->report_id)->update(\helpers::safeReportApiUpdate(array_merge([
                        'api_id' => $try_api_id,
                        'updated_at' => Carbon::now(),
                    ], $final_result)));
                    continue;
                }

                $update = [
                    'status' => 'Pending',
                    'operator_id' => '',
                    'api_operator_id' => '',
                    'remark' => $this->service . ' Pending For Rs. ' . $report->total_amount . ' Number ' . $report->number,
                    'api_partner_order_id' => $report->api_partner_order_id,
                    'order_id' => $report->order_id,
                ];

                $format = strtoupper(trim((string) ($api_details->api_format ?? '')));
                $body = (string) ($result['response'] ?? '');
                $looksSupplier = $format === 'JSON' || $format === 'XML' || str_starts_with(ltrim($body), '{') || str_starts_with(ltrim($body), '<');
                if ($result && $body !== '' && $looksSupplier) {
                    $data = \helpers::supplierPayload($body);
                    if (is_array($data) && $data !== []) {
                        $status_key = $api_details->status_value;
                        $error_key = $api_details->error_value;
                        $actual = \helpers::apiArrayGet($data, $status_key);
                        if ($actual === null) {
                            $actual = \helpers::apiArrayGet($data, strtolower((string) $status_key));
                        }

                        if ($actual === null && isset($data['Response'])) {
                            $actual = $data['Response'];
                        }
                        if ($actual === null && isset($data['status'])) {
                            $actual = $data['status'];
                        }
                        if ($actual === null) {
                            $actual = \helpers::apiArrayGet($data, $error_key);
                        }

                        $mapped = \helpers::mapApiLiveStatus($api_details, $actual, $data);
                        $robo = (\helpers::isMroboticsApi($api_details, $url) || \helpers::isMroboticsPayload($data))
                            ? \helpers::mroboticsOutcome($data)
                            : null;
                        if ($robo) {
                            $mapped = $robo['status'];
                        } elseif (\helpers::isRealChargeApi($api_details, $url) || \helpers::isRealChargePayload($data)) {
                            $forced = \helpers::mapRealChargeStatus($actual);
                            if ($forced !== null) {
                                $mapped = $forced;
                            }
                        }
                        if ($mapped) {
                            $msg = $data['remark'] ?? $data['Message'] ?? $data['message'] ?? $data['response'] ?? '';
                            $blob = \helpers::supplierPayloadMessageBlob($data).' '.(string) $actual.' '.($robo['reason'] ?? '');
                            // Resend / unsettled previous txn: keep Pending, never Failed+refund.
                            if (\helpers::supplierSaysCheckHistoryBeforeRetry($blob)) {
                                $mapped = 'Pending';
                            }
                            $update['status'] = $mapped;
                            $opId = \helpers::sanitizeOperatorId(\helpers::apiArrayGet($data, $api_details->operator_id_value) ?? '');
                            $apiOpId = \helpers::sanitizeOperatorId(\helpers::apiArrayGet($data, $api_details->order_id_value) ?? '');
                            if ($opId === '') {
                                $opId = \helpers::sanitizeOperatorId($data['field1'] ?? $data['FIELD1'] ?? '');
                            }
                            // Do not store supplier API login as operator id — looks like "who recharged".
                            $apiUser = trim((string) ($api_details->api_username ?? ''));
                            if ($apiUser !== '' && strcasecmp($opId, $apiUser) === 0) {
                                $opId = $apiOpId !== '' ? $apiOpId : '';
                            }
                            $update['operator_id'] = $opId;
                            $update['api_operator_id'] = $apiOpId;
                            $ec = trim((string) ($data['ec'] ?? $data['EC'] ?? ''));
                            if ($ec !== '' && $mapped === 'Failed') {
                                $msg = trim($msg.' EC '.$ec);
                            }
                            $checkHistory = \helpers::supplierSaysCheckHistoryBeforeRetry($blob);
                            if ($robo) {
                                if ($robo['provider_txn'] !== '') {
                                    $update['operator_id'] = \helpers::sanitizeOperatorId($robo['provider_txn']);
                                }
                                if ($robo['tnx_id'] !== '') {
                                    $update['api_operator_id'] = \helpers::sanitizeOperatorId($robo['tnx_id']);
                                }
                                if ($checkHistory) {
                                    $update['remark'] = $this->service.' Pending For Rs. '.$report->total_amount.' Number '.$report->number.'. Waiting for previous confirmation.';
                                } else {
                                    $prefix = $robo['session']
                                        ? 'MRobotics session expired. Contact MRobotics to login again.'
                                        : ($mapped === 'Success'
                                            ? $this->service.' Successful For Rs. '.$report->total_amount.' Number '.$report->number
                                            : ($mapped === 'Failed'
                                                ? $this->service.' Failed For Rs. '.$report->total_amount.' Number '.$report->number
                                                : $this->service.' Pending For Rs. '.$report->total_amount.' Number '.$report->number));
                                    $update['remark'] = \helpers::mroboticsRemark($prefix, $robo);
                                }
                                if ($robo['session']) {
                                    \helpers::alertMroboticsSession($report, $robo['reason']);
                                }
                                if ($mapped === 'Failed' && \helpers::isApiPartnerPath($report->path ?? '')) {
                                    $update['callback_status'] = 0;
                                }
                            } elseif ($mapped === 'Success') {
                                $update['remark'] = trim($this->service . ' Successful For Rs. ' . $report->total_amount . ' Number ' . $report->number . ($msg && ! $checkHistory ? ' - ' . $msg : ''));
                            } elseif ($mapped === 'Failed') {
                                $update['remark'] = trim($this->service . ' Failed For Rs. ' . $report->total_amount . ' Number ' . $report->number . ($msg && ! $checkHistory ? ' - ' . $msg : ''));
                                if (\helpers::isApiPartnerPath($report->path ?? '')) {
                                    $update['callback_status'] = 0;
                                }
                            } elseif ($mapped === 'Pending' && $checkHistory) {
                                $update['remark'] = $this->service.' Pending For Rs. '.$report->total_amount.' Number '.$report->number.'. Waiting for previous confirmation.';
                            }
                        }
                    }
                }

                // A primary Failure must not reach the user while a backup API is still waiting.
                if (($update['status'] ?? '') === 'Failed' && ! $isMrobotics && $this->laterApiRemains($api_ids_to_try, $index)) {
                    continue;
                }

                // Identity columns (user_id / path / balances) must never change on failover.
                $payload = (isset($data) && is_array($data)) ? $data : [];
                $circleId = \helpers::supplierCircleStateId($payload, $api_details);
                if ($circleId > 0 && ! \helpers::keepOperatorFetchCircle($report)) {
                    $update['state_id'] = $circleId;
                }
                DB::table('reports')->where('id', $this->report_id)->update(
                    \helpers::safeReportApiUpdate(\helpers::realRoboIdPatch(
                        array_merge(['api_id' => $try_api_id], $update),
                        $payload,
                        $report,
                        $api_details
                    ))
                );

                if ($update['status'] == 'Success') {
                    \helpers::SetCommission($this->report_id);
                    // SetCommission also tries partner callback; call again so Success never skips it.
                    try {
                        \helpers::sendApiPartnerRechargeCallback($this->report_id);
                    } catch (\Throwable $e) {
                    }

                    try {
                        $reportRow = DB::table('reports')->where('id', $this->report_id)->first();
                        $user = DB::table('users')->where('id', $reportRow->user_id)->first();
                        $content = 'Recharge successful for Rs. ' . $reportRow->total_amount . '. Order ID: ' . $reportRow->order_id;
                        \helpers::pushNotifyUser(
                            (int) $user->id,
                            'Recharge Successful',
                            $content,
                            ['order_id' => (string) $reportRow->order_id, 'amount' => (string) $reportRow->total_amount],
                            'recharge_success'
                        );
                    } catch (\Throwable $e) {
                        DB::table('apilogs')->insert([
                            'url' => 'notification-error',
                            'modal' => 'ProcessRecharge',
                            'txnid' => $this->report_id,
                            'header' => json_encode([]),
                            'request' => json_encode(['error' => $e->getMessage()]),
                            'response' => 'notification failed',
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                    }

                    $final_result = $update;
                    break;
                }

                if ($update['status'] == 'Failed') {
                    $final_result = $update;
                    if ($isMrobotics) {
                        break;
                    }
                    continue;
                }

                $final_result = $update;
                break;
            }

            if ($final_result === null) {
                // No usable supplier API ran (all inactive / self-ApiPartner skipped).
                $this->failAndRefund('No active recharge API available.');
            } elseif (($final_result['status'] ?? '') === 'Failed') {
                try {
                    \helpers::closeOpenComplaintsForReport($this->report_id, 'Recharge failed before completion.');
                    \helpers::refund_row($this->report_id);
                    \helpers::sendApiPartnerRechargeCallback($this->report_id);
                } catch (\Throwable $e) {
                    DB::table('apilogs')->insert([
                        'url' => 'refund-error',
                        'modal' => 'ProcessRecharge',
                        'txnid' => (string) $this->report_id,
                        'header' => json_encode([]),
                        'request' => json_encode(['error' => $e->getMessage()]),
                        'response' => 'refund failed',
                        'created_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]);
                }
            }
        } catch (\Throwable $th) {
            try {
                DB::table('reports')
                    ->where('id', $this->report_id)
                    ->whereIn('status', ['Under Process', 'Under Proces', 'Processing'])
                    ->update(['status' => 'Pending', 'updated_at' => Carbon::now()]);
            } catch (\Throwable $ignored) {
            }

            DB::table('apilogs')->insert([
                'url' => 'JobProcessRecharge',
                'modal' => 'ProcessRecharge',
                'txnid' => DB::table('reports')->where('id', $this->report_id)->value('order_id') ?: (string) $this->report_id,
                'header' => json_encode([]),
                'request' => json_encode(['api_id' => $this->api_id, 'provider_id' => $this->provider_id]),
                'response' => $th->getMessage(),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

            throw $th;
        }
    }

    private function laterApiRemains(array $apiIds, int $index): bool
    {
        return $index < count($apiIds) - 1;
    }

    /**
     * Mark Failed + refund when recharge cannot proceed (no provider / no API).
     */
    private function failAndRefund(string $remark): void
    {
        try {
            $report = DB::table('reports')->where('id', $this->report_id)->first();
            if (! $report || ! in_array((string) $report->status, ['Pending', 'Under Process', 'Under Proces', 'Processing'], true)) {
                return;
            }
            DB::table('reports')->where('id', $this->report_id)->update([
                'status' => 'Failed',
                'remark' => trim($this->service.' Failed — '.$remark),
                'updated_at' => Carbon::now(),
            ]);
            \helpers::closeOpenComplaintsForReport($this->report_id, $remark);
            \helpers::refund_row($this->report_id);
            \helpers::sendApiPartnerRechargeCallback($this->report_id);
        } catch (\Throwable $e) {
            try {
                DB::table('apilogs')->insert([
                    'url' => 'refund-error',
                    'modal' => 'ProcessRecharge',
                    'txnid' => (string) $this->report_id,
                    'header' => json_encode([]),
                    'request' => json_encode(['error' => $e->getMessage(), 'remark' => $remark]),
                    'response' => 'failAndRefund failed',
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            } catch (\Throwable $ignored) {
            }
        }
    }

    /**
     * Detect backup URLs that hit our own ApiPartner recharge endpoint.
     * Those debit the API-key owner's wallet and show that user as "who recharged".
     */
    private function isSelfApiPartnerUrl(string $url): bool
    {
        if ($url === '' || stripos($url, 'ApiPartner') === false || stripos($url, 'Recharge') === false) {
            return false;
        }
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return false;
        }
        $selfHosts = ['localhost', '127.0.0.1', 'netcellpay.in', 'www.netcellpay.in'];
        try {
            $reqHost = strtolower((string) (request()->getHost() ?: ''));
            if ($reqHost !== '') {
                $selfHosts[] = $reqHost;
                $selfHosts[] = 'www.'.$reqHost;
            }
        } catch (\Throwable $e) {
        }
        foreach ($selfHosts as $h) {
            if ($h !== '' && ($host === $h || str_ends_with($host, '.'.$h))) {
                return true;
            }
        }

        return false;
    }
}
