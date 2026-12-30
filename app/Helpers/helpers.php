<?php

use Carbon\Carbon;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;

use Illuminate\Http\Request;
use App\Mail\SendEmail;

class helpers

{

    

    static function Pt($data){

        echo "<pre>";print_r($data);

    }

    static function Ptd($data){

        echo "<pre>";print_r($data);die;

    }

    /**
     * Keep only columns that exist on reports (avoids insert/update SQL errors on older DBs).
     */
    public static function filterReportColumns(array $data): array
    {
        static $columns = null;

        if ($columns === null) {
            $columns = array_flip(Schema::getColumnListing('reports'));
        }

        return array_intersect_key($data, $columns);
    }

    /**
     * Fields allowed when applying supplier API live status onto a recharge row.
     * Never touch wallet / identity columns (user_id, path, balances, etc.).
     */
    public static function safeReportApiUpdate(array $data): array
    {
        $allowed = [
            'status', 'operator_id', 'api_operator_id', 'remark', 'order_id',
            'api_id', 'callback_status', 'callback_response', 'api_partner_order_id',
            'status_checked_at', 'updated_at', 'state_id',
            'provider_req_id', 'provider_txid', 'provider_recharge_id',
        ];

        return array_intersect_key($data, array_flip($allowed));
    }

    public static function isRealRoboContext(?object $api, array $data): bool
    {
        $hay = strtolower(trim((string) ($api->api_name ?? '').' '.(string) ($api->api_url ?? '')));
        if (str_contains($hay, 'realrobo')) {
            return true;
        }
        $keys = array_change_key_case($data, CASE_LOWER);

        return array_key_exists('recharge_id', $keys)
            && (array_key_exists('req_id', $keys) || array_key_exists('txid', $keys));
    }

    public static function ensureRealRoboReportColumns(): void
    {
        try {
            if (! Schema::hasTable('reports')) {
                return;
            }
            foreach ([
                'provider_req_id' => 'VARCHAR(100) NULL',
                'provider_txid' => 'VARCHAR(100) NULL',
                'provider_recharge_id' => 'VARCHAR(100) NULL',
            ] as $column => $definition) {
                if (! Schema::hasColumn('reports', $column)) {
                    DB::statement("ALTER TABLE `reports` ADD COLUMN `{$column}` {$definition}");
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Columns that exist after the runtime alter. Missing columns are skipped so a
     * status save still succeeds when ALTER is not allowed.
     */
    public static function realRoboReadyColumns(): array
    {
        self::ensureRealRoboReportColumns();
        $ready = [];
        try {
            foreach (DB::select('SHOW COLUMNS FROM `reports`') as $row) {
                $name = strtolower((string) ($row->Field ?? ''));
                if (in_array($name, ['provider_req_id', 'provider_txid', 'provider_recharge_id'], true)) {
                    $ready[$name] = true;
                }
            }
        } catch (\Throwable $e) {
        }

        return $ready;
    }

    /**
     * Save RealRobo req_id, txid and recharge_id without replacing IDs already stored.
     */
    public static function realRoboIdPatch(array $update, array $data, object $report, ?object $api = null): array
    {
        if (! self::isRealRoboContext($api, $data)) {
            return $update;
        }
        $ready = self::realRoboReadyColumns();
        $keys = array_change_key_case($data, CASE_LOWER);
        $req = trim((string) ($keys['req_id'] ?? ''));
        $txid = trim((string) ($keys['txid'] ?? ''));
        $ridField = strtolower(trim((string) ($api->recharge_id_value ?? '')));
        if ($ridField === '') {
            $ridField = 'recharge_id';
        }
        $rid = trim((string) ($keys[$ridField] ?? $keys['recharge_id'] ?? ''));
        $blank = static function ($value): bool {
            return trim((string) $value) === '';
        };

        if (isset($ready['provider_req_id']) && $req !== '' && $blank($report->provider_req_id ?? '')) {
            $update['provider_req_id'] = mb_substr($req, 0, 100);
        }
        if (isset($ready['provider_txid']) && $txid !== '' && $blank($report->provider_txid ?? '')) {
            $update['provider_txid'] = mb_substr($txid, 0, 100);
        }
        if (isset($ready['provider_recharge_id']) && $rid !== '' && $blank($report->provider_recharge_id ?? '')) {
            $update['provider_recharge_id'] = mb_substr($rid, 0, 100);
        }
        if (! $blank($report->operator_id ?? '')) {
            unset($update['operator_id']);
        } elseif ($txid !== '') {
            $update['operator_id'] = self::sanitizeOperatorId($txid);
        }
        if (! $blank($report->order_id ?? '')) {
            unset($update['order_id']);
        } elseif ($req !== '') {
            $update['order_id'] = mb_substr($req, 0, 100);
        }
        if (! $blank($report->api_operator_id ?? '')) {
            unset($update['api_operator_id']);
        }

        return $update;
    }

    /**
     * Official RealRobo circle codes. The number is never a states.id.
     * Code 0 is All States and has no circle.
     */
    public static function realRoboCircleLabel(string $code): ?string
    {
        if (! preg_match('/^\d+$/', trim($code))) {
            return null;
        }
        $labels = [
            '1' => 'Andhra Pradesh',
            '2' => 'Assam',
            '3' => 'Bihar',
            '4' => 'Chennai',
            '5' => 'Delhi',
            '6' => 'Gujarat',
            '7' => 'Haryana',
            '8' => 'Himachal Pradesh',
            '9' => 'Jammu and Kashmir',
            '10' => 'Karnataka',
            '11' => 'Kerala',
            '12' => 'Kolkata',
            '13' => 'Maharashtra',
            '14' => 'Madhya Pradesh',
            '15' => 'Mumbai',
            '16' => 'North East',
            '17' => 'Odisha',
            '18' => 'Punjab',
            '19' => 'Rajasthan',
            '20' => 'Tamil Nadu',
            '21' => 'Uttar Pradesh (East)',
            '22' => 'Uttar Pradesh (West)',
            '23' => 'West Bengal',
            '24' => 'Chhattisgarh',
            '25' => 'Jharkhand',
            '26' => 'Andaman and Nicobar Islands',
            '27' => 'North East Two',
        ];

        return $labels[(string) (int) $code] ?? null;
    }

    public static function realRoboCodeForCircleName(string $name): ?string
    {
        $needle = self::circleNameKey($name);
        if ($needle === '') {
            return null;
        }
        for ($code = 1; $code <= 27; $code++) {
            $label = self::realRoboCircleLabel((string) $code);
            if ($label !== null && self::circleNameKey($label) === $needle) {
                return (string) $code;
            }
        }
        $shared = [
            'goa' => '13',
            'uttarakhand' => '22',
            'uttaranchal' => '22',
        ];

        return $shared[$needle] ?? null;
    }

    /**
     * Mobile prepaid keeps the Operator/Circle Fetch circle. The recharge supplier must not replace it.
     */
    public static function keepOperatorFetchCircle($report): bool
    {
        $serviceId = (int) ($report->service_id ?? 0);
        $digits = preg_replace('/\D/', '', (string) ($report->number ?? '')) ?? '';

        return $serviceId !== 2 && strlen($digits) >= 10;
    }

    /**
     * Telecom circle from a supplier payload. Never uses the retailer profile.
     * RealRobo codes 1-27 are resolved by circle name. Code 0 stays unresolved.
     * MRobotics does not use the RealRobo code list.
     */
    public static function supplierCircleStateId(array $data, $api = null): int
    {
        $apiText = strtolower(trim((string) ($api->api_name ?? '').' '.(string) ($api->api_url ?? '')));
        $namedMrobotics = str_contains($apiText, 'mrobotics');
        $namedRealRobo = str_contains($apiText, 'realrobo');
        $keys = array_change_key_case($data, CASE_LOWER);
        $mroboticsShape = array_key_exists('tnx_id', $keys) || array_key_exists('lapu_id', $keys);
        $useRealRoboCodes = $namedRealRobo || (! $namedMrobotics && ! $mroboticsShape && self::isRealRoboContext(null, $data));
        if ($useRealRoboCodes) {
            $code = self::realRoboCodeFromPayload($data);
            if ($code !== null && $code !== '0') {
                $label = self::realRoboCircleLabel($code);
                if ($label !== null) {
                    $id = self::stateIdByCircleName($label);
                    if ($id > 0) {
                        return $id;
                    }
                }
            }
        }
        $name = self::supplierCircleName($data);
        if ($name === null) {
            return 0;
        }

        return self::stateIdByCircleName($name);
    }

    private static function realRoboCodeFromPayload(array $data): ?string
    {
        $sources = [$data];
        foreach ($data as $key => $value) {
            if (! is_array($value) || array_is_list($value)) {
                continue;
            }
            if (in_array(strtolower((string) $key), ['data', 'records', 'response', 'result', 'payload'], true)) {
                $sources[] = $value;
            }
        }
        $sawZero = false;
        foreach (['statecode', 'state_code', 'circlecode', 'circle_code', 'state', 'circle'] as $key) {
            foreach ($sources as $source) {
                $lower = array_change_key_case($source, CASE_LOWER);
                if (! array_key_exists($key, $lower) || is_array($lower[$key])) {
                    continue;
                }
                $raw = trim((string) $lower[$key]);
                if (! preg_match('/^\d+$/', $raw)) {
                    continue;
                }
                $num = (int) $raw;
                if ($num === 0) {
                    $sawZero = true;
                    continue;
                }
                if ($num >= 1 && $num <= 27) {
                    return (string) $num;
                }
            }
        }

        return $sawZero ? '0' : null;
    }

    private static function supplierCircleName(array $data): ?string
    {
        $sources = [$data];
        foreach ($data as $key => $value) {
            if (! is_array($value) || array_is_list($value)) {
                continue;
            }
            if (in_array(strtolower((string) $key), ['data', 'records', 'response', 'result', 'payload'], true)) {
                $sources[] = $value;
            }
        }
        foreach ([['state', 'statename', 'state_name'], ['circle', 'circlename', 'circle_name', 'comcircle']] as $keys) {
            $fromCircle = $keys[0] === 'circle';
            foreach ($sources as $source) {
                $lower = array_change_key_case($source, CASE_LOWER);
                foreach ($keys as $key) {
                    $value = self::supplierPlaceName($lower[$key] ?? null);
                    if ($value !== null && ! ($fromCircle && self::isAndamanPlaceName($value))) {
                        return $value;
                    }
                }
            }
        }

        return null;
    }

    private static function supplierPlaceName($value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        $value = trim((string) $value);
        if ($value === '' || strcasecmp($value, 'null') === 0 || ctype_digit($value)) {
            return null;
        }
        if (preg_match('/^(success|successful|failed|failure|fail|pending|error|true|false|active|ok|yes|no)$/i', $value)) {
            return null;
        }

        return $value;
    }

    private static function isAndamanPlaceName(string $name): bool
    {
        $key = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $name));

        return in_array($key, ['andaman', 'andamanandnicobar', 'andamanandnicobarislands', 'andamannicobar'], true);
    }

    public static function stateIdByCircleName(string $name): int
    {
        $needle = self::circleNameKey($name);
        $id = self::stateIdForCircleKey($needle);
        if ($id > 0) {
            return $id;
        }
        foreach (self::circleKeyFallbacks($needle) as $alt) {
            $id = self::stateIdForCircleKey($alt);
            if ($id > 0) {
                return $id;
            }
        }

        return 0;
    }

    private static function stateIdForCircleKey(string $needle): int
    {
        if ($needle === '') {
            return 0;
        }
        foreach (self::portalStates() as $state) {
            foreach (['state_name', 'mplan_state_code'] as $field) {
                $value = self::circleNameKey((string) ($state->{$field} ?? ''));
                if ($value !== '' && $value === $needle) {
                    return (int) $state->id;
                }
            }
        }

        return 0;
    }

    /**
     * Used only when the portal has no exact circle row.
     * Combined master names such as "Andhra Pradesh & Telangana" still match.
     */
    private static function circleKeyFallbacks(string $needle): array
    {
        $map = [
            'andhrapradesh' => ['andhrapradeshtelangana'],
            'telangana' => ['andhrapradeshtelangana'],
            'kerala' => ['keralalakshadweep'],
            'lakshadweep' => ['keralalakshadweep'],
            'madhyapradesh' => ['madhyapradeshchhattisgarh'],
            'chhattisgarh' => ['madhyapradeshchhattisgarh'],
            'jharkhand' => ['bihar'],
            'goa' => ['maharashtra'],
        ];

        return $map[$needle] ?? [];
    }

    private static function circleNameKey(string $name): string
    {
        $needle = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $name));
        $aliases = [
            'upw' => 'upwest',
            'uttarpradeshwest' => 'upwest',
            'upwestuttarakhand' => 'upwest',
            'upe' => 'upeast',
            'uttarpradesheast' => 'upeast',
            'delhincr' => 'delhi',
            'maharashtragoa' => 'maharashtra',
            'maharashtraandgoaexceptmumbai' => 'maharashtra',
            'kolkatta' => 'kolkata',
            'orissa' => 'odisha',
            'chhatisgarh' => 'chhattisgarh',
            'chattisgarh' => 'chhattisgarh',
            'mpchattisgarh' => 'madhyapradesh',
            'mpchhattisgarh' => 'madhyapradesh',
            'mizzoram' => 'mizoram',
            'jammukashmir' => 'jammuandkashmir',
            'jk' => 'jammuandkashmir',
            'hp' => 'himachalpradesh',
            'tn' => 'tamilnadu',
            'ap' => 'andhrapradesh',
            'mp' => 'madhyapradesh',
            'nesa' => 'northeast',
            'ne' => 'northeast',
            'biharjharkhand' => 'bihar',
            'andaman' => 'andamanandnicobarislands',
            'andamanandnicobar' => 'andamanandnicobarislands',
            'andamannicobar' => 'andamanandnicobarislands',
        ];

        return $aliases[$needle] ?? $needle;
    }

    private static function portalStates()
    {
        static $states;
        if ($states === null) {
            try {
                $states = DB::table('states')->get(['id', 'state_name', 'mplan_state_code']);
            } catch (\Throwable $e) {
                $states = collect();
            }
        }

        return $states;
    }

    /**
     * Replace API URL placeholders. Includes retailer identity so backup/failover
     * suppliers can show who actually did the recharge (not only API_USERNAME).
     */
    public static function applyApiUrlPlaceholders(string $url, $api, $report, $providerCode = '', $stateCode = '', array $extra = []): string
    {
        $user = null;
        if ($report && ! empty($report->user_id)) {
            try {
                $user = DB::table('users')->where('id', (int) $report->user_id)
                    ->first(['outlet_name', 'mobile_number', 'first_name', 'last_name']);
            } catch (\Throwable $e) {
                $user = null;
            }
        }

        $outlet = trim((string) ($user->outlet_name ?? ''));
        $mobile = trim((string) ($user->mobile_number ?? ''));
        $agent = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
        if ($agent === '') {
            $agent = $outlet !== '' ? $outlet : $mobile;
        }

        $circleName = self::reportCircleName($report);
        $stateCode = trim((string) $stateCode);
        $isRealRobo = str_contains(strtolower(trim((string) ($api->api_name ?? '').' '.(string) ($api->api_url ?? '').' '.$url)), 'realrobo');
        if ($isRealRobo && $circleName !== '' && ($stateCode === '' || $stateCode === '0')) {
            $official = self::realRoboCodeForCircleName($circleName);
            $stateCode = $official !== null ? $official : $circleName;
        }
        $circleOut = $circleName === '' ? '' : rawurlencode($circleName);
        $stateOut = ($isRealRobo && preg_match('/\s/', $stateCode)) ? rawurlencode($stateCode) : $stateCode;

        $replacements = [
            '{API_USERNAME}' => (string) ($api->api_username ?? ''),
            '{API_PASSWORD}' => (string) ($api->api_password ?? ''),
            '{API_KEY}' => (string) ($api->api_key ?? ''),
            '{NUMBER}' => (string) ($report->number ?? ''),
            '{MN}' => (string) ($report->number ?? ''),
            '{PROVIDER_CODE}' => (string) $providerCode,
            '{STATE_CODE}' => (string) $stateOut,
            '{CIRCLE}' => $circleOut,
            '{CIRCLE_NAME}' => $circleOut,
            '{STATE_NAME}' => $circleOut,
            '{AMOUNT}' => (string) ($report->total_amount ?? $report->amount ?? ''),
            '{ORDER_ID}' => (string) ($report->order_id ?? ''),
            '{REQUEST_ORDER_ID}' => (string) ($report->request_order_id ?? $report->order_id ?? ''),
            '{OUTLET_NAME}' => $outlet,
            '{USER_MOBILE}' => $mobile,
            '{USER_ID}' => (string) ($report->user_id ?? ''),
            '{AGENT_NAME}' => $agent,
            '{REQID}' => self::outboundRequestId($api, $report),
            '{SUBJECT}' => rawurlencode((string) ($extra['subject'] ?? '')),
        ];
        if (self::isRealChargeApi($api, $url)) {
            $replacements['{ORDER_ID}'] = $replacements['{REQID}'];
        }

        $built = str_replace(array_keys($replacements), array_values($replacements), $url);
        $isRechargeUrl = trim($url) !== '' && trim($url) === trim((string) ($api->api_url ?? ''));
        if ($isRealRobo && $isRechargeUrl && $circleName !== '' && ! preg_match('/(?:circle|cricle|state)(?:_?code)?=/i', $built)) {
            $built .= (str_contains($built, '?') ? '&' : '?').'circle='.$circleOut;
        }

        return $built;
    }

    public static function reportCircleName($report): string
    {
        $stateId = (int) ($report->state_id ?? 0);
        if ($stateId < 1) {
            return '';
        }
        try {
            return trim((string) DB::table('states')->where('id', $stateId)->value('state_name'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function ensureHotIndexes(): void
    {
        try {
            if (\Illuminate\Support\Facades\Cache::get('reports_hot_indexes_ok')) {
                return;
            }
            $indexes = [
                'reports_type_status_created' => 'ALTER TABLE `reports` ADD INDEX `reports_type_status_created` (`transaction_type`, `status`, `created_at`)',
                'reports_user_type_created' => 'ALTER TABLE `reports` ADD INDEX `reports_user_type_created` (`user_id`, `transaction_type`, `created_at`)',
                'reports_order_id' => 'ALTER TABLE `reports` ADD INDEX `reports_order_id` (`order_id`)',
                'reports_callback_pending' => 'ALTER TABLE `reports` ADD INDEX `reports_callback_pending` (`path`, `callback_status`, `status`)',
            ];
            foreach ($indexes as $sql) {
                try {
                    DB::statement($sql);
                } catch (\Throwable $e) {
                }
            }
            \Illuminate\Support\Facades\Cache::put('reports_hot_indexes_ok', 1, 86400);
        } catch (\Throwable $e) {
        }
    }

    public static function apiArrayGet($data, $path)
    {
        if (!is_array($data) || $path === null || $path === '') {
            return null;
        }
        $path = (string) $path;
        if (array_key_exists($path, $data)) {
            return $data[$path];
        }
        $cur = $data;
        foreach (explode('.', $path) as $seg) {
            if ($seg === '' || !is_array($cur) || !array_key_exists($seg, $cur)) {
                return null;
            }
            $cur = $cur[$seg];
        }

        return $cur;
    }

    public static function isRealChargeApi($api, string $url = ''): bool
    {
        $hay = strtolower(trim((string) ($api->api_name ?? '').' '.(string) ($api->api_url ?? '').' '.$url));

        return str_contains($hay, 'realcharge')
            || str_contains($hay, 'reqid=')
            || str_contains($hay, '{reqid}');
    }

    public static function realChargeRequestId($report): string
    {
        $id = (int) ($report->id ?? 0);
        if ($id < 1) {
            return 'RC'.strtoupper(substr(md5((string) ($report->order_id ?? '0')), 0, 18));
        }
        $code = 'RC'.(string) $id;

        return strlen($code) <= 20 ? $code : substr($code, 0, 20);
    }

    public static function loggedSupplierReqId($report): string
    {
        $orderId = trim((string) ($report->order_id ?? ''));
        if ($orderId === '' || ! \Illuminate\Support\Facades\Schema::hasTable('apilogs')) {
            return '';
        }
        try {
            $rows = DB::table('apilogs')->where('txnid', $orderId)->orderBy('id')->limit(8)->get(['url', 'request']);
        } catch (\Throwable $e) {
            return '';
        }
        foreach ($rows as $row) {
            $hay = (string) ($row->url ?? '').' '.(string) ($row->request ?? '');
            if (preg_match('/(?:^|[?&])reqid=([^&\s]+)/i', $hay, $m)) {
                $req = rawurldecode($m[1]);
                if ($req !== '' && $req[0] !== '{' && stripos($req, 'redact') === false && stripos($req, 'hidden') === false) {
                    return substr($req, 0, 40);
                }
            }
        }

        return '';
    }

    public static function outboundRequestId($api, $report): string
    {
        $logged = self::loggedSupplierReqId($report);
        if ($logged !== '') {
            return $logged;
        }
        if (self::isRealChargeApi($api, '')) {
            return self::realChargeRequestId($report);
        }

        return (string) ($report->order_id ?? '');
    }

    public static function realChargeDerivedUrl($api, string $method): ?string
    {
        $template = trim((string) ($api->api_url ?? ''));
        if (! self::isRealChargeApi($api, $template)) {
            return null;
        }
        $parts = parse_url($template);
        if (! is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
            return null;
        }
        if (! preg_match('#/apiservice\.asmx/#i', (string) $parts['path'])) {
            return null;
        }
        $path = preg_replace('#/[^/?]+$#', '/'.$method, (string) $parts['path']);
        if (! is_string($path) || strcasecmp($path, (string) $parts['path']) === 0) {
            return null;
        }
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        $token = '{API_KEY}';
        foreach ($query as $key => $value) {
            if (strcasecmp((string) $key, 'apiToken') === 0 && (string) $value !== '') {
                $token = (string) $value;
                break;
            }
        }
        $pairs = ['apiToken='.$token, 'reqid={REQID}'];
        if (strcasecmp($method, 'RegisterComplaint') === 0) {
            $pairs[] = 'reason={SUBJECT}';
        }
        $scheme = $parts['scheme'] ?? 'https';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$parts['host'].$port.$path.'?'.implode('&', $pairs);
    }

    public static function realChargeStatusDecision($api, $report, array $data, $actual): ?string
    {
        if (! self::isRealChargeApi($api, '') && ! self::isRealChargePayload($data)) {
            return null;
        }
        $remark = strtolower(trim((string) ($data['remark'] ?? $data['message'] ?? $data['Message'] ?? '')));
        $blob = self::supplierPayloadMessageBlob($data).' '.(string) $actual;
        if (self::supplierSaysCheckHistoryBeforeRetry($blob)) {
            return 'Pending';
        }
        if (preg_match('/not found|invalid req|no record|no transaction|does not exist|no recharge/', $remark)) {
            return 'Pending';
        }
        $forced = self::mapRealChargeStatus($actual);
        $responseReq = strtoupper(trim((string) ($data['reqid'] ?? $data['REQID'] ?? '')));
        $sent = strtoupper(self::outboundRequestId($api, $report));
        if ($responseReq !== '' && $sent !== '' && $responseReq !== $sent) {
            return 'Pending';
        }
        if ($forced === 'Failed' && $responseReq === '') {
            return 'Pending';
        }

        return $forced ?? 'Pending';
    }

    public static function supplierComplaintUrl($api, $report, string $subject): string
    {
        $template = trim((string) ($api->complaint_api_url ?? ''));
        if ($template === '0'
            || $template === ''
            || preg_match('#/Recharge(_v[0-9]+)?(\?|$)#i', $template)) {
            $template = (string) (self::realChargeDerivedUrl($api, 'RegisterComplaint') ?? '');
        }
        if ($template === '') {
            return '';
        }
        $providerCode = '';
        $stateCode = '';
        try {
            $providerCode = (string) self::ApiProviderCode((int) ($api->id ?? 0), (int) ($report->provider_id ?? 0));
            $stateCode = (string) self::ApiStateCode((int) ($api->id ?? 0), (int) ($report->state_id ?? 0));
        } catch (\Throwable $e) {
        }

        return self::applyApiUrlPlaceholders($template, $api, $report, $providerCode, $stateCode, ['subject' => $subject]);
    }

    public static function supplierComplaintMessage(string $body): string
    {
        $base = 'Complaint submitted. The operator can take up to 3 working days to reply.';
        $data = self::supplierPayload($body);
        $remark = trim((string) ($data['remark'] ?? $data['message'] ?? ''));
        if ($remark === '' && $body !== '' && $body[0] !== '<' && stripos($body, 'apiToken') === false) {
            $remark = trim(strip_tags($body));
        }
        if ($remark !== '' && strlen($remark) < 160 && ! preg_match('/apiToken|password|token=/i', $remark)) {
            return $base.' '.$remark;
        }

        return $base;
    }

    public static function notifySupplierComplaint($api, $report, string $subject, string $requestId): string
    {
        $base = 'Complaint submitted. The operator can take up to 3 working days to reply.';
        if (! $api) {
            return $base;
        }
        $url = self::supplierComplaintUrl($api, $report, $subject);
        if ($url === '' || preg_match('#/Recharge(_v[0-9]+)?\?#i', $url)) {
            return $base;
        }
        $method = strtoupper(trim((string) ($api->complaint_api_method ?? 'GET')));
        if (! in_array($method, ['GET', 'POST'], true)) {
            $method = 'GET';
        }
        $logFlag = ((int) ($api->store_log ?? 0) === 1) ? 'yes' : 'no';
        $result = self::curl($url, $method, '', [], $logFlag, 'COMPLAINT_URL', $requestId);

        return self::supplierComplaintMessage((string) ($result['response'] ?? ''));
    }

    public static function reportIdFromRealChargeRequestId(string $reqid): int
    {
        $reqid = strtoupper(preg_replace('/[^A-Z0-9]/', '', $reqid) ?? '');
        if (! str_starts_with($reqid, 'RC')) {
            return 0;
        }
        $id = substr($reqid, 2);

        return ctype_digit($id) ? (int) $id : 0;
    }

    public static function supplierPayload(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }
        $json = json_decode($body, true);
        if (is_array($json)) {
            return $json;
        }
        if ($body[0] !== '<') {
            return [];
        }
        $out = [];
        $stripped = preg_replace('/\sxmlns(?::[A-Za-z0-9_]+)?="[^"]*"/i', '', $body) ?? $body;
        $xml = @simplexml_load_string($stripped, 'SimpleXMLElement', LIBXML_NOCDATA);
        if ($xml) {
            $children = $xml->children();
            if (count($children) === 0) {
                foreach ($xml->getDocNamespaces(true) as $ns) {
                    $children = $xml->children($ns);
                    if (count($children) > 0) {
                        break;
                    }
                }
            }
            foreach ($children as $child) {
                $name = (string) $child->getName();
                $value = trim((string) $child);
                $out[$name] = $value;
                $out[strtolower($name)] = $value;
            }
            if ($out === []) {
                $text = trim((string) $xml);
                if ($text !== '') {
                    $out['message'] = $text;
                    $out['status'] = $text;
                }
            }
        }
        if (! isset($out['status']) && preg_match_all('/<([A-Za-z0-9_:-]+)>([^<]*)<\/\1>/', $body, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $name = $match[1];
                if (str_contains($name, ':')) {
                    $name = substr($name, (int) strrpos($name, ':') + 1);
                }
                $value = trim(html_entity_decode($match[2], ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $out[$name] = $value;
                $out[strtolower($name)] = $value;
            }
        }

        return $out;
    }

    public static function isRealChargePayload(array $data): bool
    {
        $keys = array_change_key_case($data, CASE_LOWER);

        return array_key_exists('status', $keys)
            && (array_key_exists('reqid', $keys) || array_key_exists('field1', $keys) || array_key_exists('ec', $keys));
    }

    public static function mapRealChargeStatus($actual): ?string
    {
        $word = strtoupper(trim((string) $actual));
        if (in_array($word, ['SUCCESS', 'SUCCESSFUL', 'SUCCESSFULL'], true)) {
            return 'Success';
        }
        if (in_array($word, ['FAILED', 'FAILURE', 'FAIL', 'REFUND', 'REFUNDED'], true)) {
            return 'Failed';
        }
        if (in_array($word, ['PENDING', 'PROCESS', 'PROCESSING', 'ACCEPTED'], true)) {
            return 'Pending';
        }

        return null;
    }

    public static function isMroboticsApi($api, string $url = ''): bool
    {
        $hay = strtolower(trim((string) ($api->api_name ?? '').' '.(string) ($api->api_url ?? '').' '.$url));

        return str_contains($hay, 'mrobotics') || str_contains($hay, 'rerobotics');
    }

    public static function mroboticsApiToken(object $api): string
    {
        $token = trim((string) ($api->api_key ?? ''));
        if ($token === '') {
            $token = trim((string) ($api->api_password ?? ''));
        }

        return $token;
    }

    /**
     * MRobotics recharge: POST /api/recharge with form fields, or GET /api/recharge_get.
     *
     * @return array{url: string, method: string, parameters: string, header: list<string>}|null
     */
    public static function mroboticsRechargeCall(object $api, string $url, $report, $providerCode, string $method): ?array
    {
        if (! self::isMroboticsApi($api, $url)) {
            return null;
        }

        $parts = parse_url($url);
        $path = strtolower((string) ($parts['path'] ?? ''));
        if ($path !== '' && ! str_contains($path, 'recharge')) {
            return null;
        }

        $token = self::mroboticsApiToken($api);
        if ($token === '' || str_contains($token, '{')) {
            return null;
        }

        $fields = [
            'api_token' => $token,
            'mobile_no' => (string) ($report->number ?? ''),
            'amount' => (string) ($report->total_amount ?? $report->amount ?? ''),
            'company_id' => (string) $providerCode,
            'order_id' => (string) ($report->order_id ?? ''),
            'is_stv' => 'false',
        ];

        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            return null;
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $pathPart = (string) ($parts['path'] ?? '/api/recharge');
        if ($pathPart === '' || $pathPart === '/') {
            $pathPart = '/api/recharge';
        }

        $useGet = str_contains($path, 'recharge_get') || strtoupper($method) === 'GET';
        if ($useGet) {
            if (! str_contains($path, 'recharge_get')) {
                $pathPart = preg_replace('#/recharge/?$#', '/recharge_get', $pathPart) ?: $pathPart;
            }
            $qs = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);

            return [
                'url' => $scheme.'://'.$host.$port.$pathPart.'?'.$qs,
                'method' => 'GET',
                'parameters' => '',
                'header' => [],
            ];
        }

        return [
            'url' => $scheme.'://'.$host.$port.$pathPart,
            'method' => 'POST',
            'parameters' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            'header' => ['Content-Type: application/x-www-form-urlencoded'],
        ];
    }

    public static function isMroboticsPayload(array $data): bool
    {
        $keys = array_change_key_case($data, CASE_LOWER);

        return array_key_exists('status', $keys)
            && (array_key_exists('tnx_id', $keys) || array_key_exists('lapu_id', $keys) || array_key_exists('response', $keys));
    }

    public static function mroboticsSessionMessage(string $text): bool
    {
        $text = strtolower($text);

        return str_contains($text, 'session is not valid') || str_contains($text, 'please login again');
    }

    /**
     * @return array{status: string, session: bool, final_failure: bool, reason: string, tnx_id: string, lapu_id: string, provider_txn: string}|null
     */
    public static function mroboticsOutcome(array $data): ?array
    {
        if (! self::isMroboticsPayload($data)) {
            return null;
        }
        $keys = array_change_key_case($data, CASE_LOWER);
        $statusWord = strtolower(trim((string) ($keys['status'] ?? '')));
        $responseRaw = $keys['response'] ?? null;
        $reason = is_string($responseRaw) || is_numeric($responseRaw)
            ? trim((string) $responseRaw)
            : trim((string) ($keys['message'] ?? $keys['errormessage'] ?? ''));
        $tnx = trim((string) ($keys['tnx_id'] ?? $keys['txn_id'] ?? ''));
        $lapu = trim((string) ($keys['lapu_id'] ?? ''));
        $providerTxn = trim((string) ($keys['opid'] ?? $keys['operator_id'] ?? $keys['operatorid'] ?? $keys['provider_txn'] ?? ''));
        if ($providerTxn === '') {
            $providerTxn = $tnx;
        }
        if ($providerTxn === '') {
            $recordId = trim((string) ($keys['id'] ?? ''));
            $skip = array_filter([
                $lapu,
                trim((string) ($keys['user_id'] ?? '')),
                trim((string) ($keys['company_id'] ?? '')),
                trim((string) ($keys['amount'] ?? '')),
            ], fn ($v) => $v !== '');
            if ($recordId !== '' && $recordId !== '0' && ! in_array($recordId, $skip, true)) {
                $providerTxn = $recordId;
            }
        }
        $session = self::mroboticsSessionMessage($reason.' '.$statusWord);
        $status = 'Pending';
        $final = false;
        if ($session) {
            $status = 'Pending';
        } elseif (in_array($statusWord, ['success', 'successful', 'successfull'], true)) {
            $status = 'Success';
        } elseif (in_array($statusWord, ['failure', 'failed', 'fail'], true)) {
            // Unsettled previous txn on this number — not a real failure/refund.
            if (self::supplierSaysCheckHistoryBeforeRetry($reason.' '.$statusWord)) {
                $status = 'Pending';
                $final = false;
            } else {
                $status = 'Failed';
                $final = true;
            }
        }

        return [
            'status' => $status,
            'session' => $session,
            'final_failure' => $final,
            'reason' => $reason,
            'tnx_id' => $tnx,
            'lapu_id' => $lapu,
            'provider_txn' => $providerTxn,
        ];
    }

    public static function mroboticsRemark(string $prefix, array $outcome): string
    {
        $parts = [];
        // Never echo supplier "check history / could not be verified" text to retailers.
        if (($outcome['reason'] ?? '') !== '' && ! self::supplierSaysCheckHistoryBeforeRetry((string) $outcome['reason'])) {
            $parts[] = $outcome['reason'];
        }
        if (($outcome['tnx_id'] ?? '') !== '') {
            $parts[] = 'tnx_id='.$outcome['tnx_id'];
        }
        if (($outcome['lapu_id'] ?? '') !== '') {
            $parts[] = 'lapu_id='.$outcome['lapu_id'];
        }
        if (($outcome['provider_txn'] ?? '') !== '' && ($outcome['provider_txn'] ?? '') !== ($outcome['tnx_id'] ?? '')) {
            $parts[] = 'provider_txn='.$outcome['provider_txn'];
        }
        $text = trim($prefix.($parts !== [] ? ' - '.implode(' | ', $parts) : ''));

        return mb_substr($text, 0, 240);
    }

    public static function mroboticsStoredResponse(string $orderId): string
    {
        $orderId = trim($orderId);
        if ($orderId === '' || ! \Illuminate\Support\Facades\Schema::hasTable('apilogs')) {
            return '';
        }
        try {
            $rows = DB::table('apilogs')->where('txnid', $orderId)->orderByDesc('id')->limit(8)->get(['response', 'modal']);
        } catch (\Throwable $e) {
            return '';
        }
        foreach ($rows as $row) {
            if (strcasecmp((string) ($row->modal ?? ''), 'MROBOTICS_SESSION') === 0) {
                continue;
            }
            $body = trim((string) ($row->response ?? ''));
            if ($body !== '' && self::mroboticsOutcome(self::supplierPayload($body))) {
                return $body;
            }
        }

        return '';
    }

    public static function mroboticsRequestAlreadyLogged(string $orderId): bool
    {
        $orderId = trim($orderId);
        if ($orderId === '' || ! \Illuminate\Support\Facades\Schema::hasTable('apilogs')) {
            return false;
        }
        try {
            return DB::table('apilogs')
                ->where('txnid', $orderId)
                ->where('modal', '!=', 'MROBOTICS_SESSION')
                ->where(function ($q) {
                    $q->where('url', 'like', '%mrobotics%')
                        ->orWhere('url', 'like', '%rerobotics%');
                })
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function alertMroboticsSession($report, string $reason): void
    {
        $orderId = trim((string) ($report->order_id ?? ''));
        $text = 'MRobotics session expired. Contact MRobotics to login again. Do not send this recharge again until they restore the session.'
            .($orderId !== '' ? ' Order '.$orderId.'.' : '')
            .($reason !== '' ? ' '.$reason : '');
        $text = mb_substr($text, 0, 500);
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('apilogs')) {
                $already = $orderId !== '' && DB::table('apilogs')
                    ->where('txnid', $orderId)
                    ->where('modal', 'MROBOTICS_SESSION')
                    ->exists();
                if ($already) {
                    return;
                }
                DB::table('apilogs')->insert([
                    'url' => 'mrobotics-session',
                    'modal' => 'MROBOTICS_SESSION',
                    'txnid' => $orderId !== '' ? $orderId : (string) ($report->id ?? ''),
                    'header' => '',
                    'request' => '',
                    'response' => $text,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            }
        } catch (\Throwable $e) {
        }
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('messages')) {
                return;
            }
            DB::table('messages')->insert([
                'user_id' => 1,
                'to_user_id' => 1,
                'subject' => 'MRobotics session expired',
                'msg_source' => 'SYSTEM',
                'template_id' => '',
                'content' => $text,
                'status' => 0,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function apiValueMatches($actual, $configured): bool
    {
        if ($actual === null || $configured === null || $configured === '') {
            return false;
        }
        $actual = trim((string) $actual);
        if ($actual === '') {
            return false;
        }
        foreach (preg_split('/\s*,\s*/', (string) $configured) as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            if (strcasecmp($actual, $part) === 0) {
                return true;
            }
            if (is_numeric($actual) && is_numeric($part) && (float) $actual == (float) $part) {
                return true;
            }
        }

        return false;
    }

    public static function apiSwitchOn($api, string $column): bool
    {
        if (!$api) {
            return true;
        }
        if (!isset($api->{$column})) {
            return true;
        }

        return (int) $api->{$column} === 1;
    }

    /**
     * Supplier blocked a resend because an earlier txn for this number is still unsettled.
     * Must stay Pending — never Failed/refund — until status API/callback confirms.
     */
    public static function supplierSaysCheckHistoryBeforeRetry($text): bool
    {
        $text = strtolower(trim((string) $text));
        if ($text === '') {
            return false;
        }
        if (str_contains($text, 'previous transaction status could not be verified')) {
            return true;
        }
        if (str_contains($text, 'could not be verified') && str_contains($text, 'history')) {
            return true;
        }
        if (str_contains($text, 'check history') && (str_contains($text, 'retry') || str_contains($text, 'retra'))) {
            return true;
        }

        return false;
    }

    public static function supplierPayloadMessageBlob($payload): string
    {
        if (! is_array($payload)) {
            return is_string($payload) ? $payload : '';
        }
        $responseText = $payload['response'] ?? '';
        if (is_array($responseText)) {
            $responseText = '';
        }

        return trim((string) $responseText.' '.($payload['message'] ?? $payload['Message'] ?? $payload['msg'] ?? $payload['remark'] ?? $payload['error'] ?? ''));
    }

    public static function isHardApiReject($actual, $payload = null): bool
    {
        $status = strtolower(trim((string) $actual));
        $msg = strtolower(self::supplierPayloadMessageBlob($payload));
        if (self::mroboticsSessionMessage($msg.' '.$status)) {
            return false;
        }
        // Unsettled previous txn — not a hard reject / refund signal.
        if (self::supplierSaysCheckHistoryBeforeRetry($msg.' '.$status)) {
            return false;
        }
        if ($msg !== '') {
            foreach ([
                'insufficient balance',
                'insufficient fund',
                'low balance',
                'not enough balance',
                'request rejected',
                'balance is 0',
                'zero balance',
            ] as $needle) {
                if (str_contains($msg, $needle)) {
                    return true;
                }
            }
        }

        return in_array($status, ['error', 'failed', 'failure', 'fail'], true);
    }

    public static function mapApiLiveStatus($api, $actual, $payload = null): ?string
    {
        if (is_array($payload)) {
            $responseText = $payload['response'] ?? '';
            if (! is_string($responseText)) {
                $responseText = '';
            }
            $blob = self::supplierPayloadMessageBlob($payload).' '.(string) $actual;
            if (self::mroboticsSessionMessage($blob)) {
                return 'Pending';
            }
            if (self::supplierSaysCheckHistoryBeforeRetry($blob)) {
                return 'Pending';
            }
            if (self::isMroboticsApi($api) && ($robo = self::mroboticsOutcome($payload))) {
                return $robo['status'];
            }
        }
        if (self::apiValueMatches($actual, $api->success_value ?? '')) {
            return self::apiSwitchOn($api, 'success_switch') ? 'Success' : 'Pending';
        }
        if (self::isHardApiReject($actual, $payload)) {
            return 'Failed';
        }
        if (self::apiValueMatches($actual, $api->failed_value ?? '')
            || self::apiValueMatches($actual, $api->error_value_response ?? '')) {
            return self::apiSwitchOn($api, 'failure_switch') ? 'Failed' : 'Pending';
        }
        if (self::apiValueMatches($actual, $api->refund_value ?? '')) {
            return self::apiSwitchOn($api, 'failure_switch') ? 'Failed' : 'Pending';
        }
        if (self::apiSwitchOn($api, 'pending_switch') && self::apiValueMatches($actual, $api->pending_value ?? '')) {
            return 'Pending';
        }

        return null;
    }

    public static function mapApiCallbackStatus($api, $actual): string
    {
        if (self::supplierSaysCheckHistoryBeforeRetry((string) $actual)) {
            return 'Pending';
        }
        if (self::apiValueMatches($actual, $api->callback_success_value ?? '')
            || self::apiValueMatches($actual, $api->success_value ?? '')) {
            return 'Success';
        }
        if (self::apiValueMatches($actual, $api->callback_failed_value ?? '')
            || self::apiValueMatches($actual, $api->failed_value ?? '')
            || self::apiValueMatches($actual, $api->error_value_response ?? '')) {
            return 'Failed';
        }
        if (self::apiValueMatches($actual, $api->callback_refund_value ?? '')
            || self::apiValueMatches($actual, $api->refund_value ?? '')) {
            return 'Refunded';
        }
        if (self::apiValueMatches($actual, $api->callback_pending_value ?? $api->pending_value ?? '')) {
            return 'Pending';
        }

        return 'Pending';
    }

    public static function retailerRechargeMessage($status, $amount = null, $number = null, $kind = 'Recharge'): string
    {
        $kind = stripos((string) $kind, 'bill') !== false ? 'Bill Payment' : 'Recharge';
        $statusWord = strtolower(trim((string) $status));
        $detail = '';
        if ($amount !== null && $amount !== '') {
            $detail .= ' for Rs. '.$amount;
        }
        if ($number !== null && trim((string) $number) !== '') {
            $detail .= ' on '.trim((string) $number);
        }

        if (in_array($statusWord, ['success', 'successful'], true)) {
            return $kind.' Successful'.$detail.'.';
        }
        if (in_array($statusWord, ['failed', 'failure', 'fail', 'refunded'], true)) {
            return $kind.' Failed'.$detail.'. The amount has been refunded to your wallet.';
        }

        return $kind.' Pending'.$detail.'.';
    }

    public static function isApiPartnerPath($path): bool
    {
        return strcasecmp(trim((string) $path), 'Api') === 0;
    }

    /**
     * Strip JSON/URL junk from operator ids (e.g. RC…", → RC…).
     */
    public static function sanitizeOperatorId($raw): string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || strcasecmp($raw, 'null') === 0) {
            return '';
        }
        $raw = trim($raw, " \t\n\r\0\x0B\"',");
        if (preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]{0,120})/', $raw, $m)) {
            return $m[1];
        }

        return mb_substr($raw, 0, 120);
    }

    /**
     * Placeholder / unusable partner callback hosts (DNS will always fail).
     */
    public static function isUnusableCallbackUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return true;
        }
        $bad = [
            'callbackurl.com', 'www.callbackurl.com',
            'example.com', 'www.example.com',
            'test.com', 'www.test.com',
            'localhost', '127.0.0.1',
            'yourdomain.com', 'your-callback-url.com',
        ];

        return in_array($host, $bad, true);
    }

    public static function ensurePartnerWebhookColumns(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        try {
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'webhook_secret')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `webhook_secret` TEXT NULL');
            }
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'callback_send_pending')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `callback_send_pending` TINYINT NOT NULL DEFAULT 0');
            }
            if (! Schema::hasTable('callback_deliveries')) {
                Schema::create('callback_deliveries', function ($table) {
                    $table->id();
                    $table->unsignedBigInteger('user_id')->index();
                    $table->unsignedBigInteger('report_id')->nullable()->index();
                    $table->string('order_id', 80)->nullable();
                    $table->string('event', 20);
                    $table->unsignedSmallInteger('http_code')->default(0);
                    $table->unsignedTinyInteger('delivered')->default(0);
                    $table->string('message', 160)->nullable();
                    $table->timestamp('created_at')->nullable()->index();
                });
            }
            $ready = true;
        } catch (\Throwable $e) {
        }
    }

    public static function callbackEventName($report): string
    {
        $type = (string) ($report->transaction_type ?? '');
        $status = (string) ($report->status ?? '');
        if (strcasecmp($type, 'Refund') === 0) {
            return 'refund';
        }
        if (in_array($status, self::rechargePendingStatuses(), true)) {
            return 'pending';
        }
        if (in_array(strtolower($status), ['failed', 'failure', 'fail'], true)) {
            return 'failed';
        }
        if (strcasecmp($status, 'Success') === 0) {
            return 'success';
        }

        return 'status';
    }

    public static function callbackRequestHeaders(int $userId, string $event): array
    {
        $event = preg_replace('/[^a-z]/', '', strtolower($event)) ?: 'status';
        $secret = '';
        try {
            self::ensurePartnerWebhookColumns();
            if ($userId > 0 && Schema::hasColumn('users', 'webhook_secret')) {
                $secret = self::decryptWebhookSecret(DB::table('users')->where('id', $userId)->value('webhook_secret'));
            }
        } catch (\Throwable $e) {
        }
        $headers = [];
        if ($secret !== '' || in_array($event, ['pending', 'refund', 'test'], true)) {
            $headers[] = 'X-Webhook-Event: '.$event;
        }
        if ($secret !== '') {
            $headers[] = 'X-Webhook-Secret: '.$secret;
        }

        return $headers;
    }

    public static function decryptWebhookSecret($stored): string
    {
        $stored = trim((string) $stored);
        if ($stored === '') {
            return '';
        }
        try {
            $plain = \Illuminate\Support\Facades\Crypt::decryptString($stored);
        } catch (\Throwable $e) {
            return '';
        }
        $plain = trim((string) $plain);

        return preg_match('/^[A-Za-z0-9]{24,80}$/', $plain) ? $plain : '';
    }

    public static function sendPartnerTestCallback(object $user): array
    {
        self::ensurePartnerWebhookColumns();
        $base = trim((string) ($user->callback_url ?? ''));
        if ($base === '' || ! filter_var($base, FILTER_VALIDATE_URL) || self::isUnusableCallbackUrl($base)) {
            return ['ok' => false, 'message' => 'Save a real callback URL first. The test was not sent.'];
        }
        $before = (string) DB::table('users')->where('id', $user->id)->value('wallet_balance');
        $query = http_build_query([
            'request_order_id' => 'TEST-WEBHOOK',
            'status' => 'Success',
            'amount' => '1.00',
            'order_id' => 'TEST-WEBHOOK',
            'operator_id' => 'TEST',
            'state_id' => '',
            'state_name' => '',
            'balance' => round((float) ($user->wallet_balance ?? 0), 2),
        ]);
        $url = $base.(str_contains($base, '?') ? '&' : '?').$query;
        $headers = self::callbackRequestHeaders((int) $user->id, 'test');
        $headers[] = 'X-Webhook-Test: 1';
        $result = self::curl($url, 'GET', '', $headers, 'yes', 'USER_RECHARGE_CALLBACK', 'TEST-WEBHOOK', true);
        $code = (int) ($result['code'] ?? 0);
        $err = trim((string) ($result['error'] ?? ''));
        $delivered = $err === '' && $code >= 200 && $code < 300;
        self::recordCallbackDelivery((int) $user->id, null, 'TEST-WEBHOOK', 'test', $code, $delivered, $delivered ? 'Test webhook delivered' : ($err !== '' ? $err : 'HTTP '.$code));
        $after = (string) DB::table('users')->where('id', $user->id)->value('wallet_balance');

        return [
            'ok' => $delivered,
            'message' => $delivered
                ? 'Test webhook delivered. Wallet was not changed.'
                : 'Test webhook was not accepted. Wallet was not changed.',
            'http_code' => $code,
            'wallet_same' => $before === $after,
        ];
    }

    public static function recordCallbackDelivery(int $userId, ?int $reportId, string $orderId, string $event, int $httpCode, bool $delivered, string $message): void
    {
        try {
            self::ensurePartnerWebhookColumns();
            if ($userId <= 0 || ! Schema::hasTable('callback_deliveries')) {
                return;
            }
            DB::table('callback_deliveries')->insert([
                'user_id' => $userId,
                'report_id' => $reportId,
                'order_id' => mb_substr($orderId, 0, 80),
                'event' => mb_substr($event, 0, 20),
                'http_code' => max(0, min(65535, $httpCode)),
                'delivered' => $delivered ? 1 : 0,
                'message' => mb_substr(str_replace(["\r", "\n"], ' ', $message), 0, 160),
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function callbackEventDelivered(int $reportId, string $event): bool
    {
        try {
            if ($reportId <= 0 || ! Schema::hasTable('callback_deliveries')) {
                return false;
            }

            return DB::table('callback_deliveries')
                ->where('report_id', $reportId)
                ->where('event', $event)
                ->where('delivered', 1)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function redactLoggedHeaders($header): string
    {
        $lines = is_array($header) ? $header : [(string) $header];
        $safe = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            if (preg_match('/^(authorization|x-webhook-secret|x-api-key|api-key|token|password|pin)\s*:/i', $line)) {
                $name = strstr($line, ':', true);
                $safe[] = ($name !== false ? $name : 'header').': ***';
            } else {
                $safe[] = $line;
            }
        }

        return json_encode($safe);
    }

    public static function sendApiPartnerRechargeCallback($report, bool $force = false): bool
    {
        if (is_numeric($report) || is_string($report)) {
            $report = DB::table('reports')->where('id', $report)->first();
        }
        if (! $report) {
            return false;
        }
        if (! self::isApiPartnerPath($report->path ?? '')) {
            return false;
        }
        $event = self::callbackEventName($report);
        self::ensurePartnerWebhookColumns();
        $userColumns = ['id', 'callback_url', 'wallet_balance'];
        if (Schema::hasColumn('users', 'callback_send_pending')) {
            $userColumns[] = 'callback_send_pending';
        }
        if (Schema::hasColumn('users', 'webhook_secret')) {
            $userColumns[] = 'webhook_secret';
        }
        $user = DB::table('users')->where('id', $report->user_id)->first($userColumns);
        if ($event === 'pending') {
            $pendingOn = $user && (int) ($user->callback_send_pending ?? 0) === 1;
            if (! $pendingOn) {
                return false;
            }
            if (! $force && self::callbackEventDelivered((int) $report->id, 'pending')) {
                return false;
            }
        } elseif ((int) ($report->callback_status ?? 0) === 1 && ! $force) {
            return false;
        }

        $base = $user ? trim((string) ($user->callback_url ?? '')) : '';
        if ($user === null || $base === '' || ! filter_var($base, FILTER_VALIDATE_URL) || self::isUnusableCallbackUrl($base)) {
            $reason = ($user === null || $base === '')
                ? 'Partner callback URL missing'
                : (! filter_var($base, FILTER_VALIDATE_URL)
                    ? 'Partner callback URL invalid'
                    : 'Partner callback URL is a placeholder ('.$base.') — update user Callback URL');
            self::logPartnerCallbackSkipOnce((string) ($report->order_id ?? $report->id), $base, $reason);

            return false;
        }

        $operatorId = self::sanitizeOperatorId($report->operator_id ?? '');
        if ($operatorId === '' && ! empty($report->api_operator_id)) {
            $operatorId = self::sanitizeOperatorId($report->api_operator_id);
        }
        // Prefer true operator ref when stored value is our order id / garbage.
        $orderId = (string) ($report->order_id ?? '');
        if ($operatorId !== '' && $orderId !== '' && strcasecmp($operatorId, $orderId) === 0) {
            $alt = self::sanitizeOperatorId($report->api_operator_id ?? '');
            $operatorId = ($alt !== '' && strcasecmp($alt, $orderId) !== 0) ? $alt : '';
        }

        $stateId = (int) ($report->state_id ?? 0);
        $stateName = $stateId > 0
            ? trim((string) DB::table('states')->where('id', $stateId)->value('state_name'))
            : '';
        $query = http_build_query([
            'request_order_id' => (string) ($report->request_order_id ?? ''),
            'status' => (string) $report->status,
            'amount' => (string) ($report->total_amount ?? $report->amount),
            'order_id' => $orderId,
            'operator_id' => $operatorId,
            'state_id' => $stateId > 0 ? (string) $stateId : '',
            'state_name' => $stateName,
            'balance' => round((float) ($user->wallet_balance ?? 0), 2),
        ]);
        $sep = str_contains($base, '?') ? '&' : '?';
        $url = $base.$sep.$query;
        $headers = self::callbackRequestHeaders((int) ($user->id ?? $report->user_id), $event);
        $result = self::curl($url, 'GET', '', $headers, 'yes', 'USER_RECHARGE_CALLBACK', (string) ($report->order_id ?? $report->id), true);

        $respBody = $result['response'] ?? null;
        $respErr = trim((string) ($result['error'] ?? ''));
        $respCode = (int) ($result['code'] ?? 0);
        $delivered = ($respErr === '' && $respCode >= 200 && $respCode < 300);
        if ($respBody === false || $respBody === null || $respBody === '') {
            $storedResp = $respErr !== ''
                ? json_encode(['curl_error' => $respErr, 'http_code' => $respCode], JSON_UNESCAPED_SLASHES)
                : json_encode(['http_code' => $respCode], JSON_UNESCAPED_SLASHES);
        } else {
            $storedResp = is_string($respBody) ? $respBody : json_encode($respBody);
        }

        self::recordCallbackDelivery(
            (int) ($user->id ?? $report->user_id),
            (int) $report->id,
            (string) ($report->order_id ?? ''),
            $event,
            $respCode,
            $delivered,
            $delivered ? 'Delivered' : ($respErr !== '' ? $respErr : 'HTTP '.$respCode)
        );

        // Mark sent only when delivery reached the host; leave 0 on DNS/network so cron/resend can retry after URL fix.
        // Pending stays unmarked so the later Success or Failed callback can still be sent.
        if ($event !== 'pending') {
            try {
                DB::table('reports')->where('id', $report->id)->update([
                    'callback_status' => $delivered ? 1 : 0,
                    'updated_at' => Carbon::now(),
                ]);
            } catch (\Throwable $e) {
            }
        }

        try {
            $extra = [];
            if ($delivered && Schema::hasColumn('reports', 'api_partner_call_back_url')) {
                $extra['api_partner_call_back_url'] = mb_substr($url, 0, 1900);
            }
            if (Schema::hasColumn('reports', 'api_partner_callback_response')) {
                $extra['api_partner_callback_response'] = mb_substr((string) $storedResp, 0, 20000);
            }
            if ($extra !== []) {
                $extra['updated_at'] = Carbon::now();
                DB::table('reports')->where('id', $report->id)->update($extra);
            }
        } catch (\Throwable $e) {
        }

        return $delivered;
    }

    private static function logPartnerCallbackSkipOnce(string $txnid, string $url, string $reason): void
    {
        try {
            $recent = DB::table('apilogs')
                ->where('modal', 'USER_RECHARGE_CALLBACK')
                ->where('txnid', $txnid)
                ->where('request', 'like', 'SKIP %')
                ->where('created_at', '>=', Carbon::now()->subHours(6))
                ->exists();
            if ($recent) {
                return;
            }
            DB::table('apilogs')->insert([
                'url' => $url !== '' ? $url : '(empty)',
                'modal' => 'USER_RECHARGE_CALLBACK',
                'txnid' => $txnid,
                'header' => json_encode([]),
                'request' => 'SKIP '.$reason,
                'response' => json_encode(['curl_error' => $reason, 'http_code' => 0], JSON_UNESCAPED_SLASHES),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function loginCoordinatesFromRequest($request = null): array
    {
        $req = $request ?: request();
        $bag = $req->all();

        // App payloads often nest coords: location/gps/coords
        foreach (['location', 'gps', 'coords', 'coordinate', 'coordinates', 'geo', 'position'] as $nestKey) {
            $block = $req->input($nestKey);
            if (is_array($block)) {
                $bag = array_merge($bag, $block);
                if (isset($block['coords']) && is_array($block['coords'])) {
                    $bag = array_merge($bag, $block['coords']);
                }
            } elseif (is_string($block) && str_contains($block, ',')) {
                [$a, $b] = array_pad(array_map('trim', explode(',', $block, 2)), 2, null);
                $bag['latitude'] = $bag['latitude'] ?? $a;
                $bag['longitude'] = $bag['longitude'] ?? $b;
            }
        }

        $latKeys = [
            'latitude', 'lat', 'Latitude', 'Lat', 'LAT', 'lattitude', 'latitute',
            'gps_lat', 'gpsLatitude', 'current_latitude', 'user_lat', 'userLat',
        ];
        $lngKeys = [
            'longitude', 'lng', 'long', 'Longitude', 'Lng', 'Long', 'LONG',
            'gps_lng', 'gps_long', 'gpsLongitude', 'current_longitude', 'user_lng', 'user_long', 'userLng',
        ];

        $latRaw = null;
        $lngRaw = null;
        foreach ($latKeys as $key) {
            if (array_key_exists($key, $bag) && $bag[$key] !== '' && $bag[$key] !== null) {
                $latRaw = $bag[$key];
                break;
            }
        }
        foreach ($lngKeys as $key) {
            if (array_key_exists($key, $bag) && $bag[$key] !== '' && $bag[$key] !== null) {
                $lngRaw = $bag[$key];
                break;
            }
        }

        if ($latRaw === null) {
            $latRaw = $req->header('X-Latitude', $req->header('X-Lat'));
        }
        if ($lngRaw === null) {
            $lngRaw = $req->header('X-Longitude', $req->header('X-Lng', $req->header('X-Long')));
        }

        // "12.97,77.59" single field
        if (($latRaw === null || $lngRaw === null)) {
            foreach (['latlong', 'lat_lng', 'latlng', 'geo_point'] as $comboKey) {
                $combo = $req->input($comboKey, $bag[$comboKey] ?? null);
                if (is_string($combo) && str_contains($combo, ',')) {
                    [$a, $b] = array_pad(array_map('trim', explode(',', $combo, 2)), 2, null);
                    $latRaw = $latRaw ?? $a;
                    $lngRaw = $lngRaw ?? $b;
                    break;
                }
            }
        }

        if (is_string($latRaw)) {
            $latRaw = str_replace(',', '.', trim($latRaw));
        }
        if (is_string($lngRaw)) {
            $lngRaw = str_replace(',', '.', trim($lngRaw));
        }

        if (! is_numeric($latRaw) || ! is_numeric($lngRaw)) {
            return [null, null];
        }

        $lat = round((float) $latRaw, 7);
        $lng = round((float) $lngRaw, 7);
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return [null, null];
        }

        return [$lat, $lng];
    }

    public static function googleMapsUrl($lat, $lng): ?string
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }

        $lat = (float) $lat;
        $lng = (float) $lng;
        if ($lat == 0.0 && $lng == 0.0) {
            return null;
        }

        return 'https://www.google.com/maps?q='.rawurlencode($lat.','.$lng);
    }

    /**
     * Backfill lat/lng onto the newest login_histories row for a user (APP GPS often arrives after login).
     */
    public static function backfillLatestLoginLocation(int $userId, $request = null): bool
    {
        if ($userId <= 0 || ! Schema::hasTable('login_histories')) {
            return false;
        }
        if (! Schema::hasColumn('login_histories', 'latitude') || ! Schema::hasColumn('login_histories', 'longitude')) {
            return false;
        }

        [$lat, $lng] = self::loginCoordinatesFromRequest($request);
        if ($lat === null || $lng === null) {
            return false;
        }

        try {
            $row = DB::table('login_histories')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->first(['id', 'latitude', 'longitude']);
            if (! $row) {
                return false;
            }

            $hasLat = is_numeric($row->latitude ?? null) && (float) $row->latitude != 0.0;
            $hasLng = is_numeric($row->longitude ?? null) && (float) $row->longitude != 0.0;
            if ($hasLat && $hasLng) {
                return false;
            }

            return (bool) DB::table('login_histories')->where('id', $row->id)->update([
                'latitude' => $lat,
                'longitude' => $lng,
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function ensureLoginHistoryGeoColumns(): void
    {
        try {
            if (! Schema::hasTable('login_histories')) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        foreach ([
            'latitude' => 'DECIMAL(10,7) NULL',
            'longitude' => 'DECIMAL(10,7) NULL',
            'user_agent' => 'VARCHAR(500) NULL',
            'device_info' => 'VARCHAR(255) NULL',
        ] as $column => $definition) {
            try {
                if (! Schema::hasColumn('login_histories', $column)) {
                    DB::statement("ALTER TABLE `login_histories` ADD COLUMN `{$column}` {$definition}");
                }
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * Human-readable device / browser from User-Agent (and optional app fields).
     */
    public static function describeLoginDevice(?string $userAgent = null, $request = null): string
    {
        $req = $request ?: request();
        $ua = trim((string) ($userAgent ?? $req->userAgent() ?? ''));

        $appDevice = trim((string) $req->input('device_name', $req->input('device_model', $req->input('model', ''))));
        $appOs = trim((string) $req->input('os_version', $req->input('android_version', $req->input('os', ''))));
        $deviceId = trim((string) $req->input('device_id', ''));

        if ($appDevice !== '' || $appOs !== '') {
            $parts = array_filter([$appDevice !== '' ? $appDevice : null, $appOs !== '' ? ('Android/OS '.$appOs) : null]);
            $label = implode(' · ', $parts);
            if ($deviceId !== '') {
                $label .= ' (ID: '.mb_substr($deviceId, 0, 24).')';
            }

            return $label !== '' ? $label : 'Mobile App';
        }

        if ($ua === '') {
            return 'Unknown device';
        }

        $os = 'Unknown OS';
        if (preg_match('/Android\s+([\d.]+)/i', $ua, $m)) {
            $os = 'Android '.$m[1];
        } elseif (preg_match('/iPhone OS ([\d_]+)/i', $ua, $m)) {
            $os = 'iOS '.str_replace('_', '.', $m[1]);
        } elseif (preg_match('/Windows NT ([\d.]+)/i', $ua, $m)) {
            $map = ['10.0' => '10/11', '6.3' => '8.1', '6.2' => '8', '6.1' => '7'];
            $os = 'Windows '.($map[$m[1]] ?? $m[1]);
        } elseif (preg_match('/Mac OS X ([\d_]+)/i', $ua, $m)) {
            $os = 'macOS '.str_replace('_', '.', $m[1]);
        } elseif (stripos($ua, 'Linux') !== false) {
            $os = 'Linux';
        }

        $browser = 'Browser';
        if (preg_match('/Edg\/([\d.]+)/i', $ua, $m)) {
            $browser = 'Edge '.$m[1];
        } elseif (preg_match('/Chrome\/([\d.]+)/i', $ua, $m) && stripos($ua, 'Edg') === false) {
            $browser = 'Chrome '.$m[1];
        } elseif (preg_match('/Firefox\/([\d.]+)/i', $ua, $m)) {
            $browser = 'Firefox '.$m[1];
        } elseif (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m)) {
            $browser = 'Safari '.$m[1];
        } elseif (stripos($ua, 'okhttp') !== false || stripos($ua, 'Dalvik') !== false) {
            $browser = 'Android App';
        }

        $device = 'Desktop';
        if (preg_match('/Mobile|Android|iPhone|iPad/i', $ua)) {
            if (preg_match('/iPad/i', $ua)) {
                $device = 'iPad';
            } elseif (preg_match('/iPhone/i', $ua)) {
                $device = 'iPhone';
            } else {
                $device = 'Mobile';
            }
        }

        return trim($device.' · '.$os.' · '.$browser);
    }

    public static function recordLoginHistory(int $userId, string $loginPath = 'WEB', $request = null): void
    {
        $req = $request ?: request();
        $ip = (string) ($req->ip() ?: request()->ip() ?: '');
        $ua = mb_substr((string) ($req->userAgent() ?: request()->userAgent() ?: ''), 0, 500);
        $device = self::describeLoginDevice($ua, $req);

        try {
            if (Schema::hasTable('login_histories')) {
                self::ensureLoginHistoryGeoColumns();

                $row = [
                    'user_id' => $userId,
                    'ip_address' => $ip,
                    'login_path' => $loginPath,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ];

                [$lat, $lng] = self::loginCoordinatesFromRequest($req);
                if (Schema::hasColumn('login_histories', 'latitude')) {
                    $row['latitude'] = $lat;
                }
                if (Schema::hasColumn('login_histories', 'longitude')) {
                    $row['longitude'] = $lng;
                }
                if (Schema::hasColumn('login_histories', 'user_agent')) {
                    $row['user_agent'] = $ua !== '' ? $ua : null;
                }
                if (Schema::hasColumn('login_histories', 'device_info')) {
                    $row['device_info'] = $device;
                }
                foreach (['browser', 'platform', 'device_type', 'device'] as $col) {
                    if (! Schema::hasColumn('login_histories', $col)) {
                        continue;
                    }
                    if ($col === 'device_type') {
                        $row[$col] = strtoupper($loginPath) === 'APP' ? 'Mobile' : 'Desktop';
                    } elseif ($col === 'platform') {
                        $row[$col] = strtoupper($loginPath) === 'APP' ? 'Android App' : 'Web';
                    } elseif ($col === 'browser') {
                        $row[$col] = strtoupper($loginPath) === 'APP' ? 'App' : 'Browser';
                    } elseif ($col === 'device') {
                        $row[$col] = $device;
                    }
                }

                try {
                    DB::table('login_histories')->insert($row);
                    \App\Services\AccountSecurity::noteIpChange($userId, $ip);
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            self::sendLoginAlertEmail($userId, $loginPath, $ip, $device, $ua);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Email user about successful login (IP + device). Never throws to caller.
     */
    public static function sendLoginAlertEmail(
        int $userId,
        string $loginPath,
        string $ip,
        string $device,
        string $userAgent = ''
    ): void {
        if ($userId <= 0) {
            return;
        }

        $user = DB::table('users')->where('id', $userId)->first(['id', 'first_name', 'last_name', 'outlet_name', 'email_address', 'mobile_number']);
        if (! $user) {
            return;
        }

        $email = strtolower(trim((string) ($user->email_address ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $host = '';
        try {
            $host = (string) request()->getHost();
        } catch (\Throwable $e) {
        }
        $company = null;
        try {
            $q = DB::table('companies')->where('status', '1');
            $company = $host !== '' ? (clone $q)->where('domain', $host)->first() : null;
            $company = $company ?: $q->first();
        } catch (\Throwable $e) {
        }

        // Prefer template slug login_alert; otherwise send when company email is on.
        $tpl = null;
        try {
            $tpl = self::emailTemplateForSend('login_alert');
        } catch (\Throwable $e) {
            $tpl = null;
        }

        $companyEmailOn = $company && (int) ($company->email_message ?? 0) === 1;
        if (! $tpl && ! $companyEmailOn) {
            // Still send a security alert if SMTP is configured (login alerts are important).
            $mailHost = trim((string) config('mail.mailers.smtp.host', ''));
            $mailUser = trim((string) config('mail.mailers.smtp.username', ''));
            if ($mailHost === '' || $mailUser === '') {
                return;
            }
        }

        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
        if ($name === '') {
            $name = (string) ($user->outlet_name ?: $user->mobile_number ?: 'User');
        }
        $when = Carbon::now()->format('d-m-Y h:i:s A');
        $pathLabel = strtoupper($loginPath) === 'APP' ? 'Mobile App' : 'Website';
        $maps = '';
        [$lat, $lng] = self::loginCoordinatesFromRequest();
        if ($lat !== null && $lng !== null) {
            $maps = self::googleMapsUrl($lat, $lng) ?: '';
        }

        $subject = 'New login on your NETCELL PAY account';
        $body = "Hello {$name},\n\n"
            ."A new login was detected on your NETCELL PAY account.\n\n"
            ."Date & Time: {$when}\n"
            ."Login via: {$pathLabel}\n"
            .'IP Address: '.($ip !== '' ? $ip : 'Unknown')."\n"
            ."Device: {$device}\n";
        if ($userAgent !== '') {
            $body .= 'User-Agent: '.mb_substr($userAgent, 0, 300)."\n";
        }
        if ($maps !== '') {
            $body .= "Location map: {$maps}\n";
        }
        $body .= "\nIf this was you, no action is needed.\n"
            ."If you did not log in, change your password immediately and contact support@netcellpay.in.\n\n"
            ."— NETCELL PAY Security";

        if ($tpl) {
            $subject = (string) ($tpl->subject ?: $subject);
            $content = (string) ($tpl->content ?: $body);
            $content = str_replace(
                ['{NAME}', '{IP}', '{DEVICE}', '{LOGIN_PATH}', '{TIME}', '{MOBILE}', '{USER_AGENT}', '{MAPS_URL}'],
                [$name, $ip !== '' ? $ip : 'Unknown', $device, $pathLabel, $when, (string) ($user->mobile_number ?? ''), mb_substr($userAgent, 0, 300), $maps],
                $content
            );
            $body = $content;
        }

        try {
            Mail::to($email)->queue(new SendEmail($subject, $body));
        } catch (\Throwable $e) {
            try {
                Mail::raw($body, function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                });
            } catch (\Throwable $e2) {
            }
        }
    }



    /**
     * Lock ledger rows for an order before deciding whether a wallet movement is still unpaired.
     * Callers must already hold the source report row so concurrent workers queue on one lock.
     */
    private static function lockedOrderLedger($orderId, array $types, $totalAmount = null)
    {
        $query = DB::table('reports')
            ->where('order_id', $orderId)
            ->whereIn('transaction_type', $types)
            ->orderBy('id');
        if ($totalAmount !== null) {
            $query->where('total_amount', $totalAmount);
        }

        return $query->lockForUpdate()->get();
    }

    private static function ledgerCount($rows, string $type): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if ((string) $row->transaction_type === $type && (string) $row->status === 'Success') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * A Refund row counts only when its own opening and closing balances show the wallet moved.
     * Pending-fail ledger rows copy the old balance and do not credit the wallet.
     */
    private static function settledRefundCount($rows, string $type): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if ((string) $row->transaction_type !== $type || (string) $row->status !== 'Success') {
                continue;
            }
            if ($row->opening_balance === null || $row->closing_balance === null) {
                $count++;
                continue;
            }
            $amount = (float) $row->amount;
            $delta = (float) $row->closing_balance - (float) $row->opening_balance;
            if ($type === 'Refund' && abs($delta - $amount) < 0.02) {
                $count++;
            } elseif ($type === 'Refund Reverse' && abs($delta + $amount) < 0.02) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<int, int>  $userIds
     */
    private static function lockUsersInIdOrder(array $userIds): void
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($userIds, SORT_NUMERIC);
        foreach ($userIds as $userId) {
            if ($userId > 0) {
                DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            }
        }
    }

    private static function commissionAlreadyReversed($ledger, object $commission, bool $hasParent): bool
    {
        if ($hasParent) {
            foreach ($ledger as $row) {
                if ((string) $row->transaction_type === 'Reverse Commission'
                    && (string) $row->status === 'Success'
                    && (int) ($row->parent__Id ?? 0) === (int) $commission->id) {
                    return true;
                }
            }

            return false;
        }

        return self::ledgerCountForUser($ledger, 'Reverse Commission', (int) $commission->user_id)
            >= self::ledgerCountForUser($ledger, 'Commission', (int) $commission->user_id);
    }

    private static function ledgerCountForUser($rows, string $type, int $userId): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if ((int) $row->user_id === $userId
                && (string) $row->transaction_type === $type
                && (string) $row->status === 'Success') {
                $count++;
            }
        }

        return $count;
    }

    private static function openCommissionRow($ledger, $orderTotal, int $userId, int $parentReportId, bool $hasParent): ?object
    {
        foreach ($ledger as $row) {
            if ((string) $row->transaction_type !== 'Commission' || (string) $row->status !== 'Success') {
                continue;
            }
            if ((int) $row->user_id !== $userId) {
                continue;
            }
            if (abs((float) $row->total_amount - (float) $orderTotal) > 0.0001) {
                continue;
            }
            if ($hasParent && (int) ($row->parent__Id ?? 0) !== $parentReportId) {
                continue;
            }
            if (! self::commissionAlreadyReversed($ledger, $row, $hasParent)) {
                return $row;
            }
        }

        return null;
    }

    public static function refund_row($report){

        $sourceId = is_object($report) ? ($report->id ?? 0) : $report;
        $insertedId = 0;
        $callbackReportId = 0;

        DB::transaction(function () use ($sourceId, &$insertedId, &$callbackReportId) {
            $report = DB::table('reports')->where('id', $sourceId)->lockForUpdate()->first();

            if (!$report) {
                return;
            }

            $ledger = self::lockedOrderLedger($report->order_id, ['Refund', 'Refund Reverse']);
            $refundCount = self::settledRefundCount($ledger, 'Refund');
            $refundReverseCount = self::settledRefundCount($ledger, 'Refund Reverse');

            if ($refundCount > $refundReverseCount) {
                return;
            }

            $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
            if (!$user) {
                throw new \RuntimeException('Refund wallet user not found.');
            }

            $refund['user_id'] = $user->id;

            $refund['parent__Id'] = $report->id;

            $refund['order_id'] = $report->order_id;

            $refund['number'] = $report->number;

            $refund['amount'] = $report->amount;

            $refund['total_amount'] = $report->total_amount;

            $refund['admin_commission'] = $report->admin_commission;

            $refund['api_commission'] = $report->api_commission;

            $refund['commission'] = $report->commission;

            $refund['fund_type'] = "Credit";

            $refund['transaction_type'] = "Refund";

            $refund['provider_id'] = $report->provider_id;

            $refund['service_id'] = $report->service_id;

            $refund['api_id'] = $report->api_id;

            $refund['remark'] = "Refund For Rs. ".$report->total_amount." Number ".$report->number;

            $refund['status'] = "Success";

            $refund['path'] = $report->path;

            $refund['ip_address'] = $report->ip_address;

            $refund['opening_balance'] = $user->wallet_balance;

            DB::table('users')->where('id', $report->user_id)->increment('wallet_balance', $report->amount);

            $user = DB::table('users')->where('id', $report->user_id)->first();

            $refund['closing_balance'] = $user->wallet_balance;

            $refund['transaction_date'] = Carbon::now().":".rand(111,999);

            $refund['created_at'] = Carbon::now();

            $refund['updated_at'] = Carbon::now();

            $insertedId = (int) DB::table('reports')->insertGetId(self::filterReportColumns($refund));
            $callbackReportId = (int) ($refund['parent__Id'] ?? 0) ?: $insertedId;
        });

        if ($insertedId) {
            try {
                self::sendApiPartnerRechargeCallback($callbackReportId ?: $insertedId);
            } catch (\Throwable $e) {
            }
        }

        return $insertedId;

     }



     public static function reverseRefund($report): bool
     {
         if (is_object($report)) {
             $report = $report->id ?? null;
         }
         $reversed = false;

         DB::transaction(function () use ($report, &$reversed) {
             $report = DB::table('reports')->where('id', $report)->lockForUpdate()->first();
             if (!$report) {
                 return;
             }

            $ledger = self::lockedOrderLedger($report->order_id, ['Refund', 'Refund Reverse']);
            $refundCount = self::settledRefundCount($ledger, 'Refund');
            $refundReverseCount = self::settledRefundCount($ledger, 'Refund Reverse');
            if ($refundCount <= $refundReverseCount) {
                return;
            }

             $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
             if (!$user) {
                 return;
             }
             $amount = (float) $report->amount;
             $opening = (float) $user->wallet_balance;
             DB::table('users')->where('id', $user->id)->decrement('wallet_balance', $amount);
             $user = DB::table('users')->where('id', $user->id)->first();

             DB::table('reports')->insert(self::filterReportColumns([
                 'user_id' => $user->id,
                 'parent__Id' => $report->id,
                 'order_id' => $report->order_id,
                 'number' => $report->number,
                 'amount' => $amount,
                 'total_amount' => $report->total_amount,
                 'commission' => $report->commission,
                 'fund_type' => 'Debit',
                 'transaction_type' => 'Refund Reverse',
                 'provider_id' => $report->provider_id,
                 'service_id' => $report->service_id,
                 'api_id' => $report->api_id,
                 'remark' => 'Refund reversed for Rs. '.$report->total_amount.' Number '.$report->number,
                 'status' => 'Success',
                 'path' => $report->path,
                 'ip_address' => $report->ip_address,
                 'opening_balance' => $opening,
                 'closing_balance' => $user->wallet_balance,
                 'transaction_date' => Carbon::now().':'.rand(111, 999),
                 'created_at' => Carbon::now(),
                 'updated_at' => Carbon::now(),
             ]));
             $reversed = true;
         });

         return $reversed;
     }

     public static function ReverseCommission($report)
     {
         $sourceId = is_object($report) ? ($report->id ?? 0) : $report;
         $hasParent = Schema::hasColumn('reports', 'parent__Id');

         DB::transaction(function () use ($sourceId, $hasParent) {
             $origin = DB::table('reports')->where('id', $sourceId)->lockForUpdate()->first();
             if (!$origin) {
                 return;
             }

             $ledger = self::lockedOrderLedger($origin->order_id, ['Commission', 'Reverse Commission'], $origin->total_amount);
             $reports = [];
             foreach ($ledger as $row) {
                 if ((string) $row->transaction_type === 'Commission') {
                     $reports[] = $row;
                 }
             }
             if ($reports === []) {
                 return;
             }

             $userIds = [];
             foreach ($reports as $row) {
                 $userIds[] = (int) $row->user_id;
             }
             self::lockUsersInIdOrder($userIds);

             foreach ($reports as $report) {
                 if ((string) $report->status === 'Success' && self::commissionAlreadyReversed($ledger, $report, $hasParent)) {
                     continue;
                 }
                 if ((string) $report->status !== 'Success' && $hasParent) {
                     $already = false;
                     foreach ($ledger as $row) {
                         if ((string) $row->transaction_type === 'Reverse Commission'
                             && (int) ($row->parent__Id ?? 0) === (int) $report->id) {
                             $already = true;
                             break;
                         }
                     }
                     if ($already) {
                         continue;
                     }
                 }

                 $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
                 if (!$user) {
                     throw new \RuntimeException('Commission wallet user not found.');
                 }
                 $data = [];
                 $data['user_id'] = $report->user_id;

                 $data['parent__Id'] = $report->id;

                 $data['order_id'] = $report->order_id;

                 $data['number'] = $report->number;

                 $data['amount'] = $report->amount;

                 $data['total_amount'] = $report->total_amount;

                 $data['commission'] = $report->commission;

                 $data['fund_type'] = "Debit";

                 $data['transaction_type'] = "Reverse Commission";

                 $data['provider_id'] = $report->provider_id;

                 $data['service_id'] = $report->service_id;

                 $data['api_id'] = $report->api_id;

                 $data['remark'] = "Reverse Commission For Rs. ".$report->total_amount." Number ".$report->number." Recharge Refunded";

                 $data['status'] = "Success";

                 $data['path'] = $report->path;

                 $data['ip_address'] = $report->ip_address;

                 $data['opening_balance'] = $user->wallet_balance;

                 $data['transaction_date'] = Carbon::now().":".rand(111,999);

                 $data['created_at'] = Carbon::now();

                 $data['updated_at'] = Carbon::now();

                 DB::table('users')->where('id', $user->id)->decrement('wallet_balance', $report->commission);

                 $user = DB::table('users')->where('id', $user->id)->first();

                 $data['closing_balance'] = $user->wallet_balance;

                 $update = DB::table('reports')->insertGetId(self::filterReportColumns($data));
                 $ledger->push((object) [
                     'id' => $update,
                     'user_id' => $report->user_id,
                     'parent__Id' => $report->id,
                     'transaction_type' => 'Reverse Commission',
                     'status' => 'Success',
                     'total_amount' => $report->total_amount,
                 ]);
             }
         });

         return 0;
     }



     public static function SetCommission($report)

     {

        $reportId = is_object($report) ? ($report->id ?? 0) : $report;
        try {
            self::ensureDenominationCommissionTable();
        } catch (\Throwable $e) {
        }
        $hasParent = Schema::hasColumn('reports', 'parent__Id');
        $shouldCallback = false;

        DB::transaction(function () use ($reportId, $hasParent, &$shouldCallback) {
            $origin = DB::table('reports')->where('id', $reportId)->lockForUpdate()->first();
            if (!$origin) {
                return;
            }
            $retailer = DB::table('users')->where('id', $origin->user_id)->first();
            if (!$retailer) {
                throw new \RuntimeException('Commission user not found.');
            }
            $shouldCallback = true;
            $schemeId = $retailer->scheme_id;

            $ledger = self::lockedOrderLedger($origin->order_id, ['Commission', 'Reverse Commission'], $origin->total_amount);

            $chainIds = [(int) $retailer->id];
            $cursorId = (int) $retailer->id;
            for ($level = 1; $level <= 4; $level++) {
                $cursor = DB::table('users')->where('id', $cursorId)->first();
                if (!$cursor || (int) $cursor->parent_id === 0 || (int) $cursor->parent_id === 1) {
                    break;
                }
                $chainIds[] = (int) $cursor->parent_id;
                $cursorId = (int) $cursor->parent_id;
            }
            self::lockUsersInIdOrder($chainIds);

            $source = $origin;
            $cursorId = (int) $retailer->id;
            $walked = 0;
            $columns = [1 => 'dt_commission', 2 => 'md_commission', 3 => 'wt_commission'];

            for ($level = 1; $level <= 3; $level++) {
                $cursor = DB::table('users')->where('id', $cursorId)->first();
                if (!$cursor || (int) $cursor->parent_id === 0 || (int) $cursor->parent_id === 1) {
                    break;
                }
                $parent = DB::table('users')->where('id', $cursor->parent_id)->lockForUpdate()->first();
                if (!$parent) {
                    break;
                }

                $existing = self::openCommissionRow($ledger, $origin->total_amount, (int) $parent->id, (int) $source->id, $hasParent);
                if ($existing) {
                    if (Schema::hasColumn('reports', $columns[$level])) {
                        DB::table('reports')->where('id', $origin->id)->update([$columns[$level] => $existing->commission]);
                    }
                    $source = $existing;
                    $cursorId = (int) $parent->id;
                    $walked = $level;
                    continue;
                }

                $commission = \helpers::getCommission($origin->total_amount, $schemeId, $origin->provider_id, $parent->role_id);
                $openingUser = DB::table('users')->where('id', $parent->id)->first();

                $data = [];
                $data['user_id'] = $parent->id;
                $data['parent__Id'] = $source->id;
                $data['order_id'] = $origin->order_id;
                $data['number'] = $origin->number;
                $data['amount'] = $commission;
                $data['total_amount'] = $origin->total_amount;
                $data['commission'] = $commission;
                $data['fund_type'] = 'Credit';
                $data['transaction_type'] = 'Commission';
                $data['provider_id'] = $origin->provider_id;
                $data['service_id'] = $origin->service_id;
                $data['api_id'] = $origin->api_id;
                $data['remark'] = 'Commission For Rs. '.$origin->total_amount.' Number '.$origin->number;
                $data['status'] = 'Success';
                $data['path'] = $origin->path;
                $data['ip_address'] = $origin->ip_address;
                $data['opening_balance'] = $openingUser->wallet_balance;
                $data['transaction_date'] = Carbon::now().':'.rand(111, 999);
                $data['created_at'] = Carbon::now();
                $data['updated_at'] = Carbon::now();

                DB::table('users')->where('id', $parent->id)->increment('wallet_balance', $commission);
                $parent = DB::table('users')->where('id', $parent->id)->first();
                $data['closing_balance'] = $parent->wallet_balance;

                $newId = (int) DB::table('reports')->insertGetId(self::filterReportColumns($data));
                if (Schema::hasColumn('reports', $columns[$level])) {
                    DB::table('reports')->where('id', $origin->id)->update([$columns[$level] => $commission]);
                }
                $source = DB::table('reports')->where('id', $newId)->first();
                if ($source) {
                    $ledger->push($source);
                }
                $cursorId = (int) $parent->id;
                $walked = $level;
            }

            if ($walked === 3) {
                $cursor = DB::table('users')->where('id', $cursorId)->first();
                if ($cursor && (int) $cursor->parent_id !== 0 && (int) $cursor->parent_id !== 1) {
                    DB::table('users')->where('id', $cursor->parent_id)->first();
                }
            }
        });

        if ($shouldCallback) {
            try {
                self::sendApiPartnerRechargeCallback($reportId);
            } catch (\Throwable $e) {
            }
        }

     }

    public static function ensureDenominationCommissionTable(): void
    {
        try {
            if (Schema::hasTable('scheme_commission_denominations')) {
                return;
            }
            Schema::create('scheme_commission_denominations', function ($table) {
                $table->id();
                $table->unsignedBigInteger('scheme_id')->index();
                $table->unsignedBigInteger('provider_id')->index();
                $table->decimal('min_amount', 12, 2)->default(0);
                $table->decimal('max_amount', 12, 2)->default(0);
                $table->string('md_amount_type', 50)->nullable();
                $table->decimal('md_amount_value', 12, 4)->default(0);
                $table->string('dt_amount_type', 50)->nullable();
                $table->decimal('dt_amount_value', 12, 4)->default(0);
                $table->string('rt_amount_type', 50)->nullable();
                $table->decimal('rt_amount_value', 12, 4)->default(0);
                $table->string('ap_amount_type', 50)->nullable();
                $table->decimal('ap_amount_value', 12, 4)->default(0);
                $table->timestamps();
                $table->index(['scheme_id', 'provider_id']);
            });
        } catch (\Throwable $e) {
        }
    }

    public static function denominationCommissionRow($scheme, $provider_id, $amount)
    {
        self::ensureDenominationCommissionTable();
        if (! Schema::hasTable('scheme_commission_denominations')) {
            return null;
        }

        $amount = (float) $amount;

        return DB::table('scheme_commission_denominations')
            ->where('scheme_id', $scheme)
            ->where('provider_id', $provider_id)
            ->where('min_amount', '<=', $amount)
            ->where('max_amount', '>=', $amount)
            ->orderByRaw('(max_amount - min_amount) asc')
            ->orderByDesc('id')
            ->first();
    }

    public static function getCommission($amount, $scheme, $provider_id, $role_id)

    {

        $commission = 0;

        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('schemes') || !\Illuminate\Support\Facades\Schema::hasTable('scheme_commissions')) {
                return 0;
            }

            $myscheme = DB::table('schemes')->where('id', $scheme)->first();

            

            if($myscheme && $myscheme->status == "1"){

                $comdata = null;
                if (in_array((int) $role_id, [3, 4, 5, 6], true)) {
                    $comdata = self::denominationCommissionRow($scheme, $provider_id, $amount);
                }
                if (! $comdata) {
                    $comdata = DB::table('scheme_commissions')->where('provider_id', $provider_id)->where('scheme_id', $scheme)->first();
                }

                if ($comdata) {

                    if($role_id== 6){

                        if ($comdata->rt_amount_type == "Commission Percent") {

                            $commission = $amount * $comdata->rt_amount_value / 100;

                        }else{

                            $commission = $comdata->rt_amount_value;

                        }

                    }else if($role_id== 3){

                        $apType = $comdata->ap_amount_type ?? '';
                        $apValue = $comdata->ap_amount_value ?? null;
                        if ($apType === '' || $apType === '0' || $apType === 0) {
                            $apType = $comdata->rt_amount_type;
                            $apValue = $comdata->rt_amount_value;
                        }
                        if ($apType == "Commission Percent") {
                            $commission = $amount * $apValue / 100;
                        } else {
                            $commission = $apValue;
                        }

                    }else if($role_id== 5){

                        if ($comdata->dt_amount_type == "Commission Percent") {

                            $commission = $amount * $comdata->dt_amount_value / 100;

                        }else{

                            $commission = $comdata->dt_amount_value;

                        }

                    }else if($role_id== 4){

                        if ($comdata->md_amount_type == "Commission Percent") {

                            $commission = $amount * $comdata->md_amount_value / 100;

                        }else{

                            $commission = $comdata->md_amount_value;

                        }

                    }else if($role_id== 2){

                        if ($comdata->wt_amount_type == "Commission Percent") {

                            $commission = $amount * $comdata->wt_amount_value / 100;

                        }else{

                            $commission = $comdata->wt_amount_value;

                        }

                    }else{

                        $commission = 0;

                    }

                    if($commission == null){

                        $commission = 0;

                    }

                }else{

                    $commission = 0;

                }

            }else{

                $commission = 0;

            }
        } catch (\Throwable $e) {
            return 0;
        }

        

        return $commission;

    }



    public static function ApiProviderCode($api_id, $provider_id)

    {

        $api = DB::table('apis')->where('id', $api_id)->first();

        

        if($api && $api->status == "1"){

            $api_provider_code = DB::table('api_provider_codes')->where('provider_id', $provider_id)->where('api_id', $api_id)->first();

            if ($api_provider_code) {

                

                $provider_code = $api_provider_code->provider_code;



                if($provider_code == null){

                    $provider_code = 0;

                }

            }else{

                $provider_code = 0;

            }

        }else{

            $provider_code = 0;

        }

        

        return $provider_code;

    }

    /**
     * Operator code for plan/roffer APIs (MPlan etc.), with fallback across plan API mappings.
     */
    public static function PlanProviderCode($api_id, $provider_id)
    {
        $code = self::ApiProviderCode($api_id, $provider_id);
        if ($code !== 0 && $code !== '' && $code !== null) {
            return $code;
        }

        $planApiIds = array_values(array_unique(array_filter([
            (int) $api_id,
            6, 7, 27, 30,
        ])));

        foreach ($planApiIds as $tryApiId) {
            $row = DB::table('api_provider_codes')
                ->where('provider_id', $provider_id)
                ->where('api_id', $tryApiId)
                ->first();

            if ($row && $row->provider_code !== null && $row->provider_code !== '' && $row->provider_code !== '0') {
                return $row->provider_code;
            }
        }

        return 0;
    }


    public static function ApiStateCode($api_id, $state_id)

    {

        $api = DB::table('apis')->where('id', $api_id)->first();

        

        if($api && $api->status == "1"){

            $api_state_code = DB::table('api_state_codes')->where('state_id', $state_id)->where('api_id', $api_id)->first();

            if ($api_state_code) {

                

                $state_code = $api_state_code->state_code;



                if($state_code == null){

                    $state_code = 0;

                }

            }else{

                $state_code = 0;

            }

        }else{

            $state_code = 0;

        }

        

        return $state_code;

    }



    public static function getIp()

    {

        return request()->ip();

    }



    /**
     * Safe recharge timing log — never includes credentials, PINs, or full customer numbers.
     */
    public static function logRechargeTiming(array $payload): void
    {
        try {
            DB::table('apilogs')->insert([
                'url' => 'recharge-timing',
                'modal' => 'RechargeTiming',
                'txnid' => (string) ($payload['order_ref'] ?? 'unknown'),
                'header' => json_encode([]),
                'request' => json_encode($payload),
                'response' => json_encode($payload['result'] ?? []),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // never break recharge flow for logging
        }
    }

    public static function maskOrderId(?string $orderId): string
    {
        if (!$orderId || strlen($orderId) < 8) {
            return '***';
        }

        return substr($orderId, 0, 4) . '***' . substr($orderId, -4);
    }

    /**
     * Strip credential-like query params before persisting outbound API URLs.
     */
    public static function redactUrlSecrets(string $url): string
    {
        return (string) preg_replace(
            '/((?:api[_-]?key|api[_-]?password|apitoken|username|userid|token|password|ApiPassword|Tokenid|Token|UserID))=[^&]*/i',
            '$1=[REDACTED]',
            $url
        );
    }

    /** @return list<string> */
    public static function rechargePendingStatuses(): array
    {
        return ['Pending', 'Under Process', 'Under Proces', 'Processing'];
    }

    /**
     * True while a later backup API can still change the recharge.
     * A primary Failure must stay hidden until that chain finishes.
     */
    public static function rechargeHasUnusedBackup(?object $report): bool
    {
        if (! $report || ! in_array((string) ($report->status ?? ''), self::rechargePendingStatuses(), true)) {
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

    public static function reportAllowsComplaint(?object $report): bool
    {
        if (!$report) {
            return false;
        }

        if ((int) ($report->complaint_id ?? 0) !== 0) {
            return false;
        }

        return strcasecmp(trim((string) ($report->status ?? '')), 'Success') === 0;
    }

    public static function complaintBlockMessage(?object $report): string
    {
        if (!$report) {
            return 'Record not found.';
        }

        $status = trim((string) ($report->status ?? ''));

        if (in_array($status, self::rechargePendingStatuses(), true)) {
            return 'Recharge is still pending. Complaint can be submitted only after recharge is successful.';
        }

        if ((int) ($report->complaint_id ?? 0) !== 0) {
            return 'Complaint already submitted for this recharge.';
        }

        if (strcasecmp($status, 'Success') !== 0) {
            return 'Complaint is allowed only for successful recharges.';
        }

        return 'Unable to submit complaint for this recharge.';
    }

    public static function complaintDisplayStatus(string $status): string
    {
        $word = strtolower(trim($status));
        if (in_array($word, ['sloved', 'solved', 'closed', 'clear', 'cleared'], true)) {
            return 'Clear';
        }
        if ($word === 'under review') {
            return 'Under Review';
        }

        return 'Open';
    }

    public static function closeOpenComplaintsForReport(int $reportId, string $remark, string $status = 'Closed'): void
    {
        if ($reportId <= 0) {
            return;
        }

        $complaints = DB::table('complaints')
            ->where('report_id', $reportId)
            ->whereIn('status', ['Open', 'Under Review'])
            ->get(['id']);

        if ($complaints->isEmpty()) {
            return;
        }

        $now = Carbon::now();
        foreach ($complaints as $complaint) {
            DB::table('complaints')->where('id', $complaint->id)->update([
                'decision_by' => 1,
                'decision_remark' => $remark,
                'status' => $status,
                'decision_date' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('reports')->where('id', $reportId)->update(['complaint_id' => 0]);
    }



    public static function RunApi($api_id,$provider_id,$report_id,$service)
    {
        @set_time_limit(120);
        @ignore_user_abort(true);

        $report_id = (int) $report_id;

        try {
            if (class_exists(\App\Jobs\ProcessRecharge::class)) {
                (new \App\Jobs\ProcessRecharge($api_id, $provider_id, $report_id, $service))->handle();
            }
        } catch (\Throwable $e) {
            // ProcessRecharge logs failures; return latest report row below.
        }

        $fresh = DB::table('reports')->where('id', $report_id)->first();

        return [
            'status' => $fresh->status ?? 'Pending',
            'operator_id' => $fresh->operator_id ?? '',
            'remark' => $fresh->remark ?? ($service . ' Pending'),
            'order_id' => $fresh->order_id ?? '',
        ];
    }

    /**
     * Safe request metadata for apilogs — never includes $_SERVER env secrets.
     */
    public static function safeRequestMeta(): array
    {
        return [
            'ip' => request()->ip(),
            'method' => request()->method(),
            'path' => request()->path(),
            'host' => request()->getHost(),
            'user_agent' => substr((string) request()->userAgent(), 0, 200),
            'referer' => substr((string) request()->header('referer', ''), 0, 200),
        ];
    }




    public static function whatsappPublicOrigin(): string
    {
        $candidates = [
            env('WHATSAPP_PUBLIC_ORIGIN'),
            env('ADMIN_HOST'),
            env('APP_URL'),
        ];
        foreach ($candidates as $origin) {
            $origin = rtrim((string) $origin, '/');
            $origin = preg_replace('#/admin$#i', '', $origin) ?: $origin;
            if ($origin === '') {
                continue;
            }
            if (preg_match('#^https?://(127\.0\.0\.1|localhost|0\.0\.0\.0)(:\d+)?#i', $origin)) {
                continue;
            }
            if (preg_match('#^https?://#i', $origin)) {
                return $origin;
            }
        }

        return 'https://netcellpay.in';
    }

    public static function whatsappPublicFileUrl(string $filename): string
    {
        $filename = ltrim(basename($filename), '/');
        if ($filename === '') {
            return '';
        }

        return self::whatsappPublicOrigin().'/wa-media/'.$filename;
    }

    public static function companyWhatsappLogoUrl(): string
    {
        $company = DB::table('companies')->where('id', 1)->first(['company_logo', 'company_icon']);
        $file = trim((string) ($company->company_logo ?? ''));
        if ($file === '') {
            $file = trim((string) ($company->company_icon ?? ''));
        }
        if ($file === '') {
            return '';
        }

        return self::whatsappPublicFileUrl($file);
    }

    public static function whatsappTemplateImageUrl(string $filename): string
    {
        return self::whatsappPublicFileUrl($filename);
    }

    public static function whatsappPlainMediaUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $base = ltrim(basename($path), '/');
        if ($base !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $base)) {
            return self::whatsappPublicFileUrl($base);
        }
        $cut = strtok($url, '?');

        return $cut !== false ? $cut : $url;
    }

    public static function whatsappEnabled(string $slug, $smsTmp = null): bool
    {
        try {
            if (! \App\Services\MessageSettingService::channelEnabled($slug, 'whatsapp')) {
                return false;
            }
            if ($slug !== '' && \Illuminate\Support\Facades\Schema::hasTable('whatsapp_templates')) {
                $status = DB::table('whatsapp_templates')->where('slug', $slug)->value('status');
                if ((int) $status === 1) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        return $smsTmp && (int) $smsTmp->status === 1;
    }

    public static function emailTemplateForSend(string $slug)
    {
        try {
            if (! \App\Services\MessageSettingService::emailGloballyEnabled()) {
                return null;
            }
            if (! \App\Services\MessageSettingService::channelEnabled($slug, 'email')) {
                return null;
            }
            $row = DB::table('email_templates')->where('slug', $slug)->first(['subject', 'content', 'status']);

            return ($row && (int) ($row->status ?? 0) === 1) ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function loginOtpRecentlySent($user, int $seconds = 120): bool
    {
        if (! $user || empty($user->otp) || empty($user->otp_created_at)) {
            return false;
        }
        try {
            return Carbon::parse($user->otp_created_at)->gt(Carbon::now()->subSeconds($seconds));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Parent (Master Distributor / Distributor) → own downline wallet transfer, shared by web and app.
     *
     * @return array{type: string, message: string, order_id?: string, wallet_balance?: float}
     */
    public static function transferFundToDownline(int $fromId, int $toId, float $amount, string $remark): array
    {
        if ($toId <= 0 || $toId === $fromId) {
            return ['type' => 'error', 'message' => 'Please select a valid user.'];
        }
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return ['type' => 'error', 'message' => 'Please enter a valid amount.'];
        }

        DB::beginTransaction();
        try {
            $from = DB::table('users')->where('id', $fromId)->lockForUpdate()->first();
            $to = DB::table('users')->where('id', $toId)->where('deleted_at', '!=', 1)->lockForUpdate()->first();
            if (! $from || ! $to || (int) $to->parent_id !== $fromId) {
                DB::rollBack();

                return ['type' => 'error', 'message' => 'Selected user is not in your user list.'];
            }
            if ((float) $from->wallet_balance < $amount) {
                DB::rollBack();

                return ['type' => 'error', 'message' => 'You Have Insufficient your Wallet Balance'];
            }

            $orderId = 'FND'.random_int(111111111, 999999999);
            $now = Carbon::now();
            $fromClosing = round((float) $from->wallet_balance - $amount, 2);
            $toClosing = round((float) $to->wallet_balance + $amount, 2);

            DB::table('reports')->insert(self::filterReportColumns([
                'user_id' => $from->id,
                'credit_user_id' => 0,
                'debit_user_id' => $to->id,
                'amount' => $amount,
                'total_amount' => $amount,
                'fund_type' => 'Debit',
                'transaction_type' => 'Transfer Money',
                'remark' => $remark,
                'order_id' => $orderId,
                'status' => 'Success',
                'opening_balance' => $from->wallet_balance,
                'closing_balance' => $fromClosing,
                'transaction_date' => $now.':'.rand(111, 999),
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            DB::table('users')->where('id', $from->id)->decrement('wallet_balance', $amount);

            DB::table('reports')->insert(self::filterReportColumns([
                'user_id' => $to->id,
                'credit_user_id' => $from->id,
                'debit_user_id' => 0,
                'amount' => $amount,
                'total_amount' => $amount,
                'fund_type' => 'Credit',
                'transaction_type' => 'Receive Money',
                'remark' => $remark,
                'order_id' => $orderId,
                'status' => 'Success',
                'opening_balance' => $to->wallet_balance,
                'closing_balance' => $toClosing,
                'transaction_date' => $now.':'.rand(111, 999),
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            DB::table('users')->where('id', $to->id)->increment('wallet_balance', $amount);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Downline fund transfer failed', ['from' => $fromId, 'to' => $toId, 'amount' => $amount, 'error' => $e->getMessage()]);

            return ['type' => 'error', 'message' => 'Fund transfer failed. Please try again.'];
        }

        // Notifications must never undo a completed transfer (templates may be missing).
        self::notifyFundMovement('fund_transfer', 'Debit', $from, (string) $to->first_name, $amount, $fromClosing);
        self::notifyFundMovement('fund_receive', 'Credit', $to, (string) $from->first_name, $amount, $toClosing);
        try {
            \App\Services\RetailerNoticeService::alertLowBalance($fromId);
        } catch (\Throwable $e) {
        }

        return [
            'type' => 'success',
            'message' => 'Fund Transfer Successfully',
            'order_id' => $orderId,
            'balance' => $fromClosing,
            'wallet_balance' => $fromClosing,
            'receiver_wallet_balance' => $toClosing,
            'receiver_balance' => $toClosing,
        ];
    }

    private static function notifyFundMovement(string $slug, string $type, object $user, string $by, float $amount, float $balance): void
    {
        try {
            $tmp = DB::table('sms_templates')->where('slug', $slug)->first(['template_id', 'content', 'status']);
            if (! $tmp || trim((string) $tmp->content) === '') {
                return;
            }
            $content = str_replace(
                ['{NAME}', '{TYPE}', '{AMOUNT}', '{BY}', '{CURRENT_BALANCE}'],
                [(string) $user->first_name, $type, (string) $amount, $by, (string) $balance],
                (string) $tmp->content
            );
            self::sendQueuedWhatsapp($slug, $user->id, (string) $user->mobile_number, $content, $tmp);
        } catch (\Throwable $e) {
            Log::warning('Fund '.$slug.' notification skipped: '.$e->getMessage());
        }
    }

    public static function sendQueuedWhatsapp(string $slug, $toUserId, string $mobile, string $content, $smsTmp = null): void
    {
        if ($mobile === '' || ! self::whatsappEnabled($slug, $smsTmp)) {
            return;
        }
        self::sendWhatasappMsg([
            'mobile_number' => $mobile,
            'content' => $content,
            'template_id' => (string) ($smsTmp->template_id ?? ''),
            'slug' => $slug,
        ]);
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('messages') || ! $toUserId) {
                return;
            }
            DB::table('messages')->insert([
                'user_id' => 1,
                'to_user_id' => $toUserId,
                'subject' => $slug,
                'msg_source' => 'WHATSAPP',
                'template_id' => (string) ($smsTmp->template_id ?? ''),
                'content' => $content,
                'status' => 1,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function sendWhatasappMsg($data){

        $w_api = DB::table('companies')->where('id', 1)->first(['whatsapp_request_url','whatsapp_api_method']);

        if (!$w_api) {
            return 1;
        }

        $rawUrl = trim((string) ($w_api->whatsapp_request_url ?? ''));

        if ($rawUrl === '' || $rawUrl === '0') {
            return 1;
        }

            $content = (string) ($data['content'] ?? '');
            $templateId = (string) ($data['template_id'] ?? '');
            $slug = (string) ($data['slug'] ?? '');
            $attach = !empty($data['attach_logo']);
            $attachImage = array_key_exists('attach_image', $data) ? !empty($data['attach_image']) : null;
            $imageUrl = (string) ($data['image_url'] ?? '');
            $tpl = null;

            if (\Illuminate\Support\Facades\Schema::hasTable('whatsapp_templates')) {
                if ($slug !== '') {
                    $tpl = DB::table('whatsapp_templates')->where('slug', $slug)->first();
                }
                if (!$tpl && $templateId !== '') {
                    $tpl = DB::table('whatsapp_templates')->where('template_id', $templateId)->first();
                }
                if ($tpl && !array_key_exists('attach_logo', $data)) {
                    $attach = (int) ($tpl->attach_logo ?? 0) === 1;
                }
                if ($tpl && $attachImage === null) {
                    $attachImage = (int) ($tpl->attach_image ?? 0) === 1;
                }
                if ($tpl && $content === '' && (int) ($tpl->status ?? 0) === 1) {
                    $content = (string) $tpl->content;
                    $templateId = (string) ($tpl->template_id ?: $templateId);
                }
                if ($imageUrl === '' && $tpl && !empty($tpl->image)) {
                    $imageUrl = self::whatsappTemplateImageUrl((string) $tpl->image);
                }
            }
            if ($imageUrl === '' && !empty($data['image'])) {
                $imageUrl = self::whatsappTemplateImageUrl((string) $data['image']);
            }
            $attachImage = (bool) $attachImage;

            $logoUrl = self::whatsappPlainMediaUrl(self::companyWhatsappLogoUrl());
            $imageUrl = self::whatsappPlainMediaUrl($imageUrl);
            $content = str_replace(['{LOGO}', '{LOGO_URL}', '{IMG}', '{IMAGE}', '{TEMPLATE_IMAGE}'], '', $content);
            $content = trim($content);

            $mediaFile = '';
            if ($attachImage && $imageUrl !== '') {
                $mediaFile = $imageUrl;
            } elseif ($attach && $logoUrl !== '') {
                $mediaFile = $logoUrl;
            }
            $mediaCaption = $content !== '' ? $content : 'NETCELL PAY';

            $method = $w_api->whatsapp_api_method ?: 'GET';
            $hasMediaPlaceholder = str_contains($rawUrl, '{IMG}')
                || str_contains($rawUrl, '{IMAGE}')
                || str_contains($rawUrl, '{MEDIA}')
                || str_contains($rawUrl, '{MEDIA_URL}')
                || str_contains($rawUrl, '{FILE}')
                || str_contains($rawUrl, '{LOGO}');

            $buildUrl = function (string $message, string $image) use ($rawUrl, $data, $templateId, $logoUrl) {
                $u = $rawUrl;
                $u = str_replace('{MOB}', (string) ($data['mobile_number'] ?? ''), $u);
                $u = str_replace('{MSG}', rawurlencode($message), $u);
                $u = str_replace('{TMP_ID}', rawurlencode($templateId), $u);
                $u = str_replace('{TMPID}', rawurlencode($templateId), $u);
                $u = str_replace('{LOGO}', rawurlencode($image !== '' ? $image : $logoUrl), $u);
                $u = str_replace('{IMG}', rawurlencode($image), $u);
                $u = str_replace('{IMAGE}', rawurlencode($image), $u);
                $u = str_replace('{MEDIA}', rawurlencode($image), $u);
                $u = str_replace('{MEDIA_URL}', rawurlencode($image), $u);
                $u = str_replace('{FILE}', rawurlencode($image), $u);

                return $u;
            };

            $header = [];
            $parameters = '';
            if ($content !== '') {
                \helpers::curl($buildUrl($content, ''), $method, $parameters, $header, 'yes', 'WHATSAPP_URL', 'WAS'.date('YmdHis').rand(11111, 999999));
            }
            if ($mediaFile !== '' && $hasMediaPlaceholder) {
                \helpers::curl($buildUrl($mediaCaption, $mediaFile), $method, $parameters, $header, 'yes', 'WHATSAPP_URL', 'WAS'.date('YmdHis').rand(11111, 999999).'I0');
            }

            return 0;
    }



    /** @deprecated Legacy FCM Server Key is not used. Use FcmHttpV1Service. */
    public static function fcmServerKey(): ?string
    {
        return null;
    }

    public static function ensureUserPushColumns(): void
    {
        foreach ([
            'android_fcm_token' => 'TEXT NULL',
            'fcm_token' => 'TEXT NULL',
            'device_token' => 'TEXT NULL',
        ] as $column => $definition) {
            try {
                if (! Schema::hasColumn('users', $column)) {
                    DB::statement("ALTER TABLE `users` ADD COLUMN `{$column}` {$definition}");
                } else {
                    DB::statement("ALTER TABLE `users` MODIFY COLUMN `{$column}` TEXT NULL");
                }
            } catch (\Throwable $e) {
            }
        }
    }

    public static function ensureUserAppVersionColumns(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (! Schema::hasTable('users')) {
            return;
        }
        foreach ([
            'app_version' => 'VARCHAR(32) NULL',
            'app_version_code' => 'INT NULL',
            'app_version_updated_at' => 'DATETIME NULL',
            'last_device_name' => 'VARCHAR(120) NULL',
        ] as $column => $definition) {
            try {
                if (! Schema::hasColumn('users', $column)) {
                    DB::statement("ALTER TABLE `users` ADD COLUMN `{$column}` {$definition}");
                }
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * Persist Android app version from API payload. Never overwrite with empty/null.
     * Reads only version keys — does not merge/mutate the request (login/home stay unchanged).
     */
    public static function saveUserAppVersionFromRequest(int $userId, Request $request): void
    {
        try {
            if ($userId <= 0) {
                return;
            }
            self::ensureUserAppVersionColumns();
            if (! Schema::hasColumn('users', 'app_version')) {
                return;
            }

            $payload = [];
            $json = json_decode($request->getContent(), true);
            if (is_array($json)) {
                $payload = $json;
            }
            foreach (['app_version', 'app_version_code', 'device_name', 'device_model'] as $key) {
                if (! array_key_exists($key, $payload) && $request->exists($key)) {
                    $payload[$key] = $request->input($key);
                }
            }

            $version = trim((string) ($payload['app_version'] ?? ''));
            if (strlen($version) > 32) {
                $version = substr($version, 0, 32);
            }

            $codeRaw = $payload['app_version_code'] ?? null;
            $code = null;
            if ($codeRaw !== null && $codeRaw !== '' && is_numeric($codeRaw)) {
                $code = (int) $codeRaw;
            }

            $device = trim((string) ($payload['device_name'] ?? ''));
            if ($device === '') {
                $device = trim((string) ($payload['device_model'] ?? ''));
            }
            if (strlen($device) > 120) {
                $device = substr($device, 0, 120);
            }

            if ($version === '' && $code === null && $device === '') {
                return;
            }

            $update = [];
            if ($version !== '') {
                $update['app_version'] = $version;
            }
            if ($code !== null && Schema::hasColumn('users', 'app_version_code')) {
                $update['app_version_code'] = $code;
            }
            if ($device !== '' && Schema::hasColumn('users', 'last_device_name')) {
                $update['last_device_name'] = $device;
            }
            if ($update === []) {
                return;
            }
            if (($version !== '' || $code !== null) && Schema::hasColumn('users', 'app_version_updated_at')) {
                $update['app_version_updated_at'] = Carbon::now();
            }
            DB::table('users')->where('id', $userId)->update($update);
        } catch (\Throwable $e) {
        }
    }

    public static function extractPushTokenFromRequest(Request $request): ?string
    {
        $deviceId = trim((string) $request->input('device_id', ''));

        $keys = [
            'android_fcm_token', 'android_token', 'fcm_token', 'device_token', 'firebase_token',
            'fcm_id', 'gcm_id', 'app_token', 'fcm',
            'notification_token', 'push_token', 'gcm_token', 'registration_id',
            'firebaseToken', 'fcmToken',
        ];
        foreach ($keys as $key) {
            $value = trim((string) $request->input($key, ''));
            if (self::isLikelyPushToken($value, $deviceId)) {
                return $value;
            }
        }

        $raw = json_decode($request->getContent(), true);
        if (is_array($raw)) {
            foreach ($keys as $key) {
                $value = trim((string) ($raw[$key] ?? ''));
                if (self::isLikelyPushToken($value, $deviceId)) {
                    return $value;
                }
            }
        }

        foreach ([
            'HTTP_FCM_TOKEN', 'HTTP_DEVICE_TOKEN', 'HTTP_X_FCM_TOKEN', 'HTTP_X_DEVICE_TOKEN',
            'HTTP_ANDROID_FCM_TOKEN', 'HTTP_X_ANDROID_FCM_TOKEN',
        ] as $header) {
            $value = trim((string) ($request->server($header) ?? ''));
            if (self::isLikelyPushToken($value, $deviceId)) {
                return $value;
            }
        }

        return null;
    }

    private static function isLikelyPushToken(string $value, string $deviceId = ''): bool
    {
        if ($value === '' || preg_match('/\s/', $value)) {
            return false;
        }
        // FCM registration tokens are long; avoid saving device_id / short UUIDs.
        if (strlen($value) < 64) {
            return false;
        }
        if ($deviceId !== '' && hash_equals($deviceId, $value)) {
            return false;
        }
        // Typical UUID / android id shapes
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)) {
            return false;
        }

        return true;
    }

    public static function saveUserPushToken(int $userId, ?string $token): void
    {
        // Never overwrite a good token with empty/null.
        if ($userId <= 0 || ! $token || ! self::isLikelyPushToken($token)) {
            return;
        }

        self::ensureUserPushColumns();

        try {
            $existing = null;
            try {
                $existing = DB::table('users')->where('id', $userId)->first();
            } catch (\Throwable $e) {
                $existing = null;
            }
            if ($existing) {
                $current = trim((string) ($existing->android_fcm_token ?? $existing->fcm_token ?? $existing->device_token ?? ''));
                if ($current !== '' && hash_equals($current, $token)) {
                    return;
                }
            }

            DB::table('users')->where('id', $userId)->update([
                'android_fcm_token' => $token,
                'fcm_token' => $token,
                'device_token' => $token,
                'updated_at' => Carbon::now(),
            ]);
            \Log::info('saveUserPushToken ok', ['user_id' => $userId, 'len' => strlen($token)]);
        } catch (\Throwable $e) {
            \Log::warning('saveUserPushToken failed: '.$e->getMessage());
        }
    }

    public static function clearUserPushToken(int $userId, ?string $invalidToken = null): void
    {
        if ($userId <= 0) {
            return;
        }
        self::ensureUserPushColumns();
        try {
            $query = DB::table('users')->where('id', $userId);
            if ($invalidToken) {
                $query->where(function ($q) use ($invalidToken) {
                    $q->where('android_fcm_token', $invalidToken)
                        ->orWhere('fcm_token', $invalidToken)
                        ->orWhere('device_token', $invalidToken);
                });
            }
            $query->update([
                'android_fcm_token' => null,
                'fcm_token' => null,
                'device_token' => null,
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('clearUserPushToken failed: '.$e->getMessage());
        }
    }

    public static function userPushToken(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        self::ensureUserPushColumns();
        try {
            $user = DB::table('users')->where('id', $userId)->first([
                'android_fcm_token', 'fcm_token', 'device_token',
            ]);
            foreach (['android_fcm_token', 'fcm_token', 'device_token'] as $col) {
                $token = trim((string) ($user->{$col} ?? ''));
                if ($token !== '') {
                    return $token;
                }
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    public static function pushNotifyUser(int $userId, string $title, string $body, array $data = [], string $subject = 'app_notification'): bool
    {
        if (! \App\Services\MessageSettingService::channelEnabled($subject, 'push')) {
            return false;
        }
        if ($userId <= 0) {
            return false;
        }

        self::ensureUserPushColumns();

        try {
            if (Schema::hasTable('messages')) {
                DB::table('messages')->insert([
                    'user_id' => 1,
                    'to_user_id' => $userId,
                    'subject' => $subject,
                    'msg_source' => 'PUSH',
                    'template_id' => 0,
                    'content' => $body,
                    'status' => 0,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning('pushNotifyUser message insert failed: '.$e->getMessage());
        }

        try {
            $token = self::userPushToken($userId);
            if (! $token) {
                return false;
            }

            $ok = self::sendFcmNotification($token, $title, $body, $data, $userId);

            return (bool) $ok;
        } catch (\Throwable $e) {
            \Log::warning('pushNotifyUser failed: '.$e->getMessage());

            return false;
        }
    }

    public static function fetchUserNotifications(int $userId, int $limit = 20)
    {
        if ($userId <= 0 || ! Schema::hasTable('messages')) {
            return collect();
        }

        try {
            $hasRead = Schema::hasColumn('messages', 'read_at');
            $hasCampaign = Schema::hasColumn('messages', 'campaign_id');
            $hasRich = Schema::hasColumn('messages', 'content_html');
            $hasCampaignTable = $hasCampaign && Schema::hasTable('notification_campaigns');
            $columns = ['messages.id', 'messages.subject', 'messages.content', 'messages.status', 'messages.created_at'];
            if ($hasRead) {
                $columns[] = 'messages.read_at';
            }
            if ($hasCampaign) {
                $columns[] = 'messages.campaign_id';
            }
            if ($hasRich) {
                $columns[] = 'messages.content_html';
            }
            if ($hasCampaignTable) {
                foreach (['category', 'priority', 'image_url', 'banner_url', 'button_label', 'action_url', 'deep_link', 'body_html'] as $column) {
                    if (Schema::hasColumn('notification_campaigns', $column)) {
                        $columns[] = 'notification_campaigns.'.$column;
                    }
                }
            }
            foreach (['category' => 'message_category', 'priority' => 'message_priority', 'image_url' => 'message_image_url'] as $column => $alias) {
                if (Schema::hasColumn('messages', $column)) {
                    $columns[] = 'messages.'.$column.' as '.$alias;
                }
            }

            $query = DB::table('messages')
                ->where('messages.to_user_id', $userId)
                ->where('messages.msg_source', 'PUSH')
                ->whereNotIn('messages.status', [4, 9]);
            if ($hasCampaignTable) {
                $query->leftJoin('notification_campaigns', 'notification_campaigns.id', '=', 'messages.campaign_id');
            }

            return $query
                ->orderByDesc('messages.id')
                ->take($limit)
                ->get($columns)
                ->map(function ($row) use ($hasRead, $hasCampaign, $hasRich) {
                    $readAt = $hasRead ? ($row->read_at ?? null) : null;
                    $isCampaign = $hasCampaign && $row->campaign_id !== null;
                    $row->read_at = $readAt;
                    $row->is_read = ($isCampaign ? $readAt !== null : ((int) $row->status !== 0 || $readAt !== null)) ? 1 : 0;
                    $rich = $hasRich ? (string) ($row->content_html ?? '') : '';
                    if ($rich === '' && ! empty($row->body_html)) {
                        $rich = (string) $row->body_html;
                    }
                    $row->rich_body = $rich;
                    $row->category = strtolower(trim((string) ($row->category ?? '')));
                    if ($row->category === '') {
                        $row->category = strtolower(trim((string) ($row->message_category ?? '')));
                    }
                    $row->priority = strtolower(trim((string) ($row->priority ?? '')));
                    if ($row->priority === '') {
                        $row->priority = strtolower(trim((string) ($row->message_priority ?? '')));
                    }
                    $row->image_url = (string) ($row->image_url ?? '');
                    if ($row->image_url === '') {
                        $row->image_url = (string) ($row->message_image_url ?? '');
                    }
                    unset($row->message_category, $row->message_priority, $row->message_image_url);
                    $row->banner_url = (string) ($row->banner_url ?? '');
                    $row->image = $row->image_url;
                    $row->banner = $row->banner_url;
                    $row->action_url = (string) ($row->action_url ?? '');
                    $row->button_label = trim((string) ($row->button_label ?? ''));
                    if ($row->button_label === '' && preg_match('#^https://#i', $row->action_url)) {
                        $row->button_label = 'Open';
                    }
                    $row->deep_link = (string) ($row->deep_link ?? '');
                    $row->campaign_id = $isCampaign ? (int) $row->campaign_id : 0;
                    unset($row->content_html, $row->body_html);

                    return $row;
                });
        } catch (\Throwable $e) {
            return collect();
        }
    }

    public static function countUnreadNotifications(int $userId): int
    {
        if ($userId <= 0 || ! Schema::hasTable('messages')) {
            return 0;
        }

        try {
            $query = DB::table('messages')
                ->where('to_user_id', $userId)
                ->where('msg_source', 'PUSH')
                ->whereNotIn('status', [4, 9]);
            if (Schema::hasColumn('messages', 'campaign_id') && Schema::hasColumn('messages', 'read_at')) {
                $query->where(function ($inner) {
                    $inner->where(function ($legacy) {
                        $legacy->whereNull('campaign_id')->where('status', 0);
                    })->orWhere(function ($campaign) {
                        $campaign->whereNotNull('campaign_id')->whereNull('read_at');
                    });
                });
            } else {
                $query->where('status', 0);
            }

            return (int) $query->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Active news/announcements (status=1 and not expired).
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function activeAnnouncements(int $limit = 20, ?int $roleId = null)
    {
        if (! Schema::hasTable('announcements')) {
            return collect();
        }

        try {
            $today = Carbon::today()->format('Y-m-d');
            $q = DB::table('announcements')->orderByDesc('id');

            if (Schema::hasColumn('announcements', 'status')) {
                $q->where('status', 1);
            }
            if (Schema::hasColumn('announcements', 'expiry_date')) {
                $q->where(function ($w) use ($today) {
                    $w->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today);
                });
            }

            $rows = $q->limit($limit * 3)->get();
            if ($roleId !== null && Schema::hasColumn('announcements', 'target_roles')) {
                $rows = $rows->filter(function ($row) use ($roleId) {
                    if (empty($row->target_roles)) {
                        return true;
                    }
                    $targets = json_decode((string) $row->target_roles, true);

                    return is_array($targets) && in_array($roleId, array_map('intval', $targets), true);
                })->values();
            }

            return $rows->take($limit);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    /** Combined text for app/dashboard (backward compatible string). */
    public static function activeAnnouncementText(?int $roleId = null): string
    {
        $rows = self::activeAnnouncements(10, $roleId);
        if ($rows->isEmpty()) {
            return '';
        }

        return $rows->map(function ($row) {
            $title = trim((string) ($row->title ?? ''));
            $message = trim(strip_tags((string) ($row->message ?? '')));
            if ($title !== '' && $message !== '') {
                return $title.': '.$message;
            }

            return $message !== '' ? $message : $title;
        })->filter()->implode(' | ');
    }

    /** Pull a UPI ID out of a plain VPA or a upi:// link. */
    public static function upiVpa(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') {
            return '';
        }
        if (preg_match('/(?:^|[?&])pa=([^&\s]+)/', $raw, $matches)) {
            $raw = strtolower(trim(rawurldecode($matches[1])));
        }
        if (preg_match('/^[a-z0-9][a-z0-9.\-_]{0,255}@[a-z0-9][a-z0-9.\-]{1,64}$/', $raw)) {
            return $raw;
        }

        return '';
    }

    /** Buttons the retailer app already knows how to open. */
    public static function retailerPayMethods(int $upiOn, int $qrOn): array
    {
        $methods = [];
        if ($upiOn === 1) {
            $methods[] = [
                'title' => 'PAY VIA UPI APP',
                'url' => 'payment_one_gateway',
                'back_path' => 'done',
                'r_type' => '_system',
            ];
        }
        if ($qrOn === 1) {
            $methods[] = [
                'title' => 'PAY VIA QR CODE',
                'url' => 'payment_upi_gateway',
                'back_path' => 'done',
                'r_type' => '_system',
            ];
        }

        return $methods;
    }

    /** UPI id saved in Payment Gateway settings. A value without @ is not a UPI ID and is not sent to the app. */
    public static function appPaymentIds(): array
    {
        $empty = [
            'upi_id' => '',
            'qr_upi_id' => '',
            'upi_on' => 0,
            'qr_on' => 0,
            'upi_min' => '',
            'upi_max' => '',
            'qr_min' => '',
            'qr_max' => '',
            'youpi' => 0,
            'pay_method' => [],
        ];
        try {
            $company = DB::table('companies')->where('id', 1)->first();
            if (! $company) {
                if (\App\Services\Youpi\YoupiClient::configured()) {
                    return array_merge($empty, [
                        'upi_id' => '',
                        'qr_upi_id' => '',
                        'upi_on' => 1,
                        'qr_on' => 1,
                        'youpi' => 1,
                        'pay_method' => self::retailerPayMethods(1, 1),
                    ]);
                }

                return $empty;
            }
            $youpi = \App\Services\Youpi\YoupiClient::configured();
            $upiOn = $youpi ? 1 : 0;
            $qrOn = $youpi ? 1 : 0;

            return [
                'upi_id' => '',
                'qr_upi_id' => '',
                'upi_on' => $upiOn,
                'qr_on' => $qrOn,
                'youpi' => $youpi ? 1 : 0,
                'pay_method' => self::retailerPayMethods($upiOn, $qrOn),
                'upi_min' => (string) ($company->payment_gateway_min ?? ''),
                'upi_max' => (string) ($company->payment_gateway_max ?? ''),
                'qr_min' => (string) ($company->payment_gateway_min ?? ''),
                'qr_max' => (string) ($company->payment_gateway_max ?? ''),
            ];
        } catch (\Throwable $e) {
            return $empty;
        }
    }

    /** Company deposit accounts saved in Admin → System → Banks (user id 1, status ON). */
    public static function depositBankDetails(): array
    {
        try {
            if (! Schema::hasTable('banks')) {
                return [];
            }
            $rows = DB::table('banks')
                ->where('user_id', 1)
                ->where('status', 1)
                ->where('deleted_at', '!=', 1)
                ->orderByDesc('id')
                ->get(['id', 'account_name', 'account_number', 'bank_name', 'bank_branch', 'ifsc_code', 'account_type', 'bank_logo', 'status']);
            $base = rtrim((string) env('ADMIN_HOST'), '/');
            $out = [];
            foreach ($rows as $row) {
                $logo = (string) ($row->bank_logo ?? '');
                $out[] = [
                    'id' => (int) $row->id,
                    'account_name' => (string) $row->account_name,
                    'account_number' => (string) $row->account_number,
                    'bank_name' => (string) $row->bank_name,
                    'bank_branch' => (string) $row->bank_branch,
                    'ifsc_code' => (string) $row->ifsc_code,
                    'ifsc' => (string) $row->ifsc_code,
                    'account_type' => (string) $row->account_type,
                    'bank_logo' => $logo,
                    'bank_logo_url' => ($base !== '' && $logo !== '') ? $base.'/public/bank_logo/'.$logo : '',
                    'status' => (int) $row->status,
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function markNotificationsRead(int $userId, ?array $ids = null): void
    {
        if ($userId <= 0 || ! Schema::hasTable('messages')) {
            return;
        }

        try {
            $now = Carbon::now();
            $scoped = DB::table('messages')
                ->where('to_user_id', $userId)
                ->where('msg_source', 'PUSH');
            if (is_array($ids) && count($ids) > 0) {
                $scoped->whereIn('id', $ids);
            }

            if (Schema::hasColumn('messages', 'campaign_id') && Schema::hasColumn('messages', 'read_at')) {
                (clone $scoped)
                    ->whereNotNull('campaign_id')
                    ->whereNull('read_at')
                    ->update([
                        'read_at' => $now,
                        'updated_at' => $now,
                    ]);
                (clone $scoped)
                    ->whereNull('campaign_id')
                    ->where('status', 0)
                    ->update([
                        'status' => 1,
                        'read_at' => $now,
                        'updated_at' => $now,
                    ]);

                return;
            }

            $scoped->where('status', 0)->update([
                'status' => 1,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Soft-hide push inbox rows for a retailer (status=9 = user cleared/deleted).
     * fetchUserNotifications already excludes status=4; also exclude 9.
     *
     * @param  array<int,int>|null  $ids  null = clear all for user; [] = nothing; non-empty = those ids
     */
    public static function clearUserPushNotifications(int $userId, ?array $ids = null): int
    {
        if ($userId <= 0 || ! Schema::hasTable('messages')) {
            return 0;
        }
        if (is_array($ids) && count($ids) === 0) {
            return 0;
        }

        try {
            $query = DB::table('messages')
                ->where('to_user_id', $userId)
                ->whereIn('msg_source', ['PUSH', 'NOTIFICATION']);
            if (is_array($ids)) {
                $query->whereIn('id', array_values(array_unique(array_map('intval', $ids))));
            }

            return (int) $query->update([
                'status' => 9,
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function sendFcmNotification($token, $title, $body, $data = [], int $userId = 0)
    {
        try {
            return \App\Services\FcmHttpV1Service::send((string) $token, (string) $title, (string) $body, is_array($data) ? $data : [], $userId);
        } catch (\Throwable $e) {
            \Log::warning('sendFcmNotification exception: '.$e->getMessage());

            return false;
        }
    }


    public static function curl($url , $method='GET', $parameters = null, $header = [], $log="no", $modal="none", $txnid="none", $followRedirects = false)
    {   

        $curl = curl_init();

        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, FALSE);

        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, FALSE);

        curl_setopt($curl, CURLOPT_URL, $url);

        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);

        curl_setopt($curl, CURLOPT_MAXREDIRS, 5);

        if ($followRedirects) {
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
        }

        curl_setopt($curl, CURLOPT_ENCODING, "");

        $connectTimeout = max(3, (int) env('RECHARGE_API_CONNECT_TIMEOUT', 5));
        try {
            $timeout = \App\Services\SystemSettingService::rechargeApiTimeout();
        } catch (\Throwable $e) {
            $timeout = max($connectTimeout, (int) env('RECHARGE_API_TIMEOUT', 30));
        }
        $timeout = max($connectTimeout, $timeout);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);

        curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);

        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);

        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);

        if($parameters != ""){

            curl_setopt($curl, CURLOPT_POSTFIELDS, $parameters);

        }



        if(sizeof($header) > 0){

            curl_setopt($curl, CURLOPT_HTTPHEADER, $header);

        }

        

        $response = curl_exec($curl);

        $err = curl_error($curl);

        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);

        curl_close($curl);

        if($log != "no"){

            try {
                $body = $response;
                if (($body === false || $body === null || $body === '') && $err) {
                    $body = json_encode(['curl_error' => $err, 'http_code' => $code], JSON_UNESCAPED_SLASHES);
                } elseif (is_string($body)) {
                    $body = mb_substr($body, 0, 20000);
                }

                DB::table('apilogs')->insert([

                    "url" => self::redactUrlSecrets($url),

                    "modal" => $modal,

                    "txnid" => $txnid,

                    "header" => self::redactLoggedHeaders($header),

                    "request" => (function () use ($parameters, $url, $method) {
                        if (is_string($parameters) || $parameters === null || $parameters === '') {
                            $req = (string) $parameters;
                        } else {
                            $req = json_encode($parameters);
                        }
                        if (trim($req) === '' && is_string($url) && str_contains($url, '?')) {
                            $req = strtoupper((string) $method).' '.$url;
                        }

                        return self::redactUrlSecrets($req);
                    })(),

                    "response" => is_string($body) ? $body : json_encode($body),

                    'created_at' => Carbon::now(),

                    'updated_at' => Carbon::now()

                ]);
            } catch (\Throwable $e) {
                // API logging should never break the primary request flow.
            }

        }



        return ["response" => $response, "error" => $err, 'code' => $code];

    }

    protected static function shouldStoreSupplierApiLog(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host || !Schema::hasTable('apis')) {
            return true;
        }

        try {
            $apis = DB::table('apis')
                ->where('deleted_at', '!=', 1)
                ->get(['store_log', 'api_url', 'balance_check_url', 'complaint_api_url']);
        } catch (\Throwable $e) {
            return true;
        }

        $matched = false;
        foreach ($apis as $api) {
            foreach ([$api->api_url ?? '', $api->balance_check_url ?? '', $api->complaint_api_url ?? '', $api->status_check_url ?? ''] as $apiUrl) {
                $apiHost = parse_url((string) $apiUrl, PHP_URL_HOST);
                if ($apiHost && strcasecmp($apiHost, $host) === 0) {
                    $matched = true;
                    if ((int) ($api->store_log ?? 0) === 1) {
                        return true;
                    }
                }
            }
        }

        return !$matched;
    }


    public static function isProviderDownForUser($providerId, $userId): bool
    {
        try {
            if (!Schema::hasTable('provider_user_downs')) {
                return false;
            }

            return DB::table('provider_user_downs')
                ->where('provider_id', (int) $providerId)
                ->where('user_id', (int) $userId)
                ->where('status', 1)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Block a recharge amount for an operator, or for one user on that operator.
     * Returns an error message when blocked. Missing tables never block.
     */
    public static function blockedDenominationMessage($userId, $providerId, $amount): ?string
    {
        $providerId = (int) $providerId;
        $userId = (int) $userId;
        $amount = round((float) $amount, 2);
        if ($providerId <= 0 || $amount <= 0) {
            return null;
        }

        try {
            if (Schema::hasTable('operator_denomination_blocks')) {
                $rows = DB::table('operator_denomination_blocks')
                    ->where('provider_id', $providerId)
                    ->where('status', 1)
                    ->get(['amounts']);
                foreach ($rows as $row) {
                    if (self::amountIsListed((string) ($row->amounts ?? ''), $amount)) {
                        return 'This amount is blocked for this operator. Contact admin.';
                    }
                }
            }
            if ($userId > 0 && Schema::hasTable('user_operator_denomination_blocks')) {
                $rows = DB::table('user_operator_denomination_blocks')
                    ->where('provider_id', $providerId)
                    ->where('user_id', $userId)
                    ->where('status', 1)
                    ->get(['amounts']);
                foreach ($rows as $row) {
                    if (self::amountIsListed((string) ($row->amounts ?? ''), $amount)) {
                        return 'This amount is blocked for your account on this operator. Contact admin.';
                    }
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    private static function amountIsListed(string $csv, float $amount): bool
    {
        foreach (preg_split('/\s*,\s*/', $csv) as $part) {
            $part = trim((string) $part);
            if ($part !== '' && is_numeric($part) && abs(round((float) $part, 2) - $amount) < 0.001) {
                return true;
            }
        }

        return false;
    }

    public static function checkApis($route,$post,$user){
        $route_api_id = 0;
        try {
            if($route == 'amount_wize'){
                if (!\Illuminate\Support\Facades\Schema::hasTable('amount_wize_switch')) {
                    return 0;
                }
                $chk_amount_wize = DB::table('amount_wize_switch')->where('provider_id', $post->provider_id)->where('status', 1)->first();
                if ($chk_amount_wize) {
                    $amounts = explode(",", $chk_amount_wize->amount);
                    foreach ($amounts as $amount) {
                        if ($post->amount == $amount) {
                            $route_api_id = $chk_amount_wize->api_id;
                        }
                    }
                }
            }else if($route == 'user_wize'){
                if (!\Illuminate\Support\Facades\Schema::hasTable('user_wize_switch')) {
                    return 0;
                }
                $chk_user_wize_switch = DB::table('user_wize_switch')->where('provider_id', $post->provider_id)->where('user_id', $user->id)->where('state_id', $post->state_id)->where('status', 1)->first();
                if ($chk_user_wize_switch) {
                    
                    $amounts = explode(",", $chk_user_wize_switch->amount);
                    foreach ($amounts as $amount) {
                        if ($post->amount == $amount) {
                            $route_api_id = $chk_user_wize_switch->api_id;
                        }
                    }
                    if($chk_user_wize_switch->amount == 0 ||$chk_user_wize_switch->amount == ""){
                        $route_api_id = $chk_user_wize_switch->api_id;
                    }
                }
            }else if($route == 'state_wize'){
                $route_api_id = self::stateWiseApiId($post, $user);
            }else{
                $provider = DB::table('providers')->where('id', $post->provider_id)->first();
                $route_api_id = (int) ($provider->api_id ?? 0);
            }
        } catch (\Throwable $e) {
            return 0;
        }
        return $route_api_id;
    }

    public static function stateWiseApiId($post, $user): int
    {
        $providerId = (int) ($post->provider_id ?? 0);
        $stateId = (int) ($post->state_id ?? 0);
        $amount = (float) ($post->amount ?? 0);
        $userId = (int) ($user->id ?? 0);
        if ($providerId <= 0 || $stateId <= 0) {
            return 0;
        }

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('state_wize_switch')) {
                $rows = DB::table('state_wize_switch')
                    ->where('provider_id', $providerId)
                    ->where('status', 1)
                    ->whereIn('state_id', [$stateId, 0])
                    ->orderByRaw('CASE WHEN state_id = ? THEN 0 ELSE 1 END', [$stateId])
                    ->orderByDesc('id')
                    ->get();
                $allAmountsApi = 0;
                foreach ($rows as $row) {
                    if (! self::routingAmountMatches((string) ($row->amount ?? ''), $amount)) {
                        continue;
                    }
                    if (self::routingAmountIsAll((string) ($row->amount ?? ''))) {
                        if ($allAmountsApi === 0) {
                            $allAmountsApi = (int) $row->api_id;
                        }
                        continue;
                    }

                    return (int) $row->api_id;
                }
                if ($allAmountsApi > 0) {
                    return $allAmountsApi;
                }
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('general_routings')) {
                $rows = DB::table('general_routings')
                    ->where('status', 'Active')
                    ->where('provider_id', $providerId)
                    ->where('circle_id', $stateId)
                    ->orderBy('priority')
                    ->orderByDesc('id')
                    ->get();
                foreach ($rows as $row) {
                    $rowUser = (int) ($row->user_id ?? 0);
                    if ($rowUser > 0 && $rowUser !== $userId) {
                        continue;
                    }
                    if (! self::routingAmountMatches((string) ($row->amounts ?? ''), $amount)) {
                        continue;
                    }
                    $apiId = (int) trim(explode(',', (string) ($row->primary_api_ids ?? ''))[0]);
                    if ($apiId > 0) {
                        return $apiId;
                    }
                }
            }
        } catch (\Throwable $e) {
            return 0;
        }

        return 0;
    }

    public static function routingAmountIsAll(string $amounts): bool
    {
        $amounts = trim($amounts);

        return $amounts === '' || $amounts === '0' || $amounts === '*' || strcasecmp($amounts, 'all') === 0;
    }

    public static function routingAmountMatches(string $amounts, float $amount): bool
    {
        if (self::routingAmountIsAll($amounts)) {
            return true;
        }
        foreach (preg_split('/\s*,\s*/', $amounts) as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            if (str_contains($part, '-')) {
                [$from, $to] = array_pad(explode('-', $part, 2), 2, '');
                if (is_numeric($from) && is_numeric($to) && $amount >= (float) $from && $amount <= (float) $to) {
                    return true;
                }
            } elseif (is_numeric($part) && abs($amount - (float) $part) < 0.001) {
                return true;
            }
        }

        return false;
    }

    public static function normalizeUserPin($pin): string
    {
        $digits = preg_replace('/\D/', '', (string) $pin);

        return str_pad(substr($digits, -4), 4, '0', STR_PAD_LEFT);
    }

    public static function verifyUserPin($stored, $entered): bool
    {
        if ($stored === null || $stored === '') {
            return false;
        }

        return hash_equals(self::normalizeUserPin($stored), self::normalizeUserPin($entered));
    }

    /**
     * Verify user password with bcrypt, legacy plain-text, or visible_password fallback.
     * Re-hashes legacy/plain matches automatically.
     */
    public static function verifyUserPassword(string $plain, object $user): bool
    {
        $plain = (string) $plain;
        $hash = (string) ($user->password ?? '');

        if ($hash !== '' && str_starts_with($hash, '$2y$') && Hash::check($plain, $hash)) {
            return true;
        }

        if ($hash !== '' && !str_starts_with($hash, '$2y$') && hash_equals($hash, $plain)) {
            DB::table('users')->where('id', $user->id)->update([
                'password' => Hash::make($plain),
                'visible_password' => $plain,
                'updated_at' => now(),
            ]);

            return true;
        }

        $visible = (string) ($user->visible_password ?? '');
        if ($visible === '' && !empty($user->id)) {
            $visible = (string) DB::table('users')->where('id', $user->id)->value('visible_password');
        }

        if ($visible !== '' && hash_equals($visible, $plain)) {
            DB::table('users')->where('id', $user->id)->update([
                'password' => Hash::make($plain),
                'visible_password' => $plain,
                'updated_at' => now(),
            ]);

            return true;
        }

        return false;
    }

    public static function ensureVisiblePasswordColumn(): void
    {
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'visible_password')) {
            return;
        }

        \Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->string('visible_password', 255)->nullable()->after('password');
        });
    }

    public static function userPasswordUpdateFields(string $plain): array
    {
        self::ensureVisiblePasswordColumn();

        return [
            'password' => Hash::make($plain),
            'visible_password' => $plain,
            'updated_at' => now(),
        ];
    }

    public static function passwordFromMobile($mobile): string
    {
        $digits = preg_replace('/\D+/', '', (string) $mobile);
        if (strlen($digits) >= 8) {
            return substr($digits, -8);
        }

        return str_pad($digits !== '' ? $digits : '0', 8, '0', STR_PAD_LEFT);
    }

    public static function ensureFailToSuccessTable(): void
    {
        if (Schema::hasTable('supplier_fail_to_success')) {
            return;
        }
        Schema::create('supplier_fail_to_success', function ($table) {
            $table->id();
            $table->string('recharge_id', 100)->nullable();
            $table->unsignedBigInteger('report_id')->nullable()->index();
            $table->unsignedBigInteger('provider_id')->nullable();
            $table->string('number', 30)->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->unsignedBigInteger('last_api_id')->nullable();
            $table->unsignedBigInteger('response_api_id')->nullable();
            $table->text('response')->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamp('recharge_time')->nullable();
            $table->timestamp('response_time')->nullable();
            $table->timestamps();
        });
    }

    public static function recordFailToSuccess($report, string $source = 'manual', string $response = '', string $remark = ''): void
    {
        try {
            self::ensureFailToSuccessTable();
            if (is_numeric($report) || is_string($report)) {
                $report = DB::table('reports')->where('id', $report)->first();
            }
            if (! $report) {
                return;
            }
            if (DB::table('supplier_fail_to_success')->where('report_id', $report->id)->exists()) {
                return;
            }
            DB::table('supplier_fail_to_success')->insert([
                'recharge_id' => $report->order_id,
                'report_id' => $report->id,
                'provider_id' => $report->provider_id,
                'number' => $report->number,
                'amount' => $report->amount,
                'last_api_id' => $report->api_id,
                'response_api_id' => $report->api_id,
                'response' => $response !== '' ? $response : $source,
                'remark' => $remark !== '' ? $remark : 'Failed/Refunded changed to Success',
                'recharge_time' => $report->created_at,
                'response_time' => Carbon::now(),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function ensureApiPartnerCommissionColumns(): void
    {
        try {
            if (! Schema::hasTable('scheme_commissions')) {
                return;
            }
            if (! Schema::hasColumn('scheme_commissions', 'ap_amount_type')) {
                Schema::table('scheme_commissions', function ($table) {
                    $table->string('ap_amount_type', 50)->nullable();
                });
            }
            if (! Schema::hasColumn('scheme_commissions', 'ap_amount_value')) {
                Schema::table('scheme_commissions', function ($table) {
                    $table->decimal('ap_amount_value', 12, 4)->default(0);
                });
            }
        } catch (\Throwable $e) {
        }
    }

    public static function ensureServiceIconColumn(): void
    {
        try {
            if (! Schema::hasTable('services')) {
                return;
            }
            if (! Schema::hasColumn('services', 'service_icon')) {
                Schema::table('services', function ($table) {
                    $table->string('service_icon', 255)->nullable();
                });
            }
        } catch (\Throwable $e) {
        }
    }

    public static function ensureServiceDownColumn(): void
    {
        try {
            if (! Schema::hasTable('services')) {
                return;
            }
            if (! Schema::hasColumn('services', 'service_down')) {
                Schema::table('services', function ($table) {
                    $table->unsignedTinyInteger('service_down')->default(0);
                });
            }
        } catch (\Throwable $e) {
        }
    }

    public static function serviceIconRelativePath(?string $icon, string $fallback = 'service_icon/mobile_1.png'): string
    {
        $icon = trim((string) $icon);
        if ($icon === '') {
            return $fallback;
        }
        if (preg_match('#^https?://#i', $icon)) {
            $path = parse_url($icon, PHP_URL_PATH) ?: '';
            $path = ltrim((string) $path, '/');
            if (strpos($path, 'admin/') === 0) {
                $path = substr($path, 6);
            }

            return $path !== '' ? $path : $fallback;
        }

        return str_contains($icon, '/') ? ltrim($icon, '/') : 'service_icon/'.$icon;
    }

    public static function syncServiceIconFile(string $relative): void
    {
        $relative = str_replace(['\\', '..'], ['/', ''], ltrim($relative, '/'));
        if ($relative === '') {
            return;
        }
        $userFile = public_path($relative);
        if (is_file($userFile)) {
            return;
        }
        $adminFile = base_path('admin'.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if (! is_file($adminFile)) {
            return;
        }
        $dir = dirname($userFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        @copy($adminFile, $userFile);
    }

    public static function servicePublicUrl(?string $icon, string $fallback = 'service_icon/mobile_1.png'): string
    {
        $relative = self::serviceIconRelativePath($icon, $fallback);
        self::syncServiceIconFile($relative);

        $version = '';
        $local = public_path($relative);
        if (is_file($local)) {
            $version = (string) filemtime($local);

            return asset($relative).($version !== '' ? '?v='.$version : '');
        }

        $adminHost = rtrim((string) env('ADMIN_HOST', ''), '/');
        if ($adminHost !== '') {
            return $adminHost.'/'.$relative;
        }

        return asset($relative);
    }

    public static function serviceCatalogItems(string $group = 'recharge', bool $absoluteUrls = false): array
    {
        $items = config('recharge_services.'.$group, []);
        $fallback = $group === 'bbps' ? 'service_logo/10.png' : 'service_icon/mobile_1.png';

        try {
            self::ensureServiceIconColumn();
            self::ensureServiceDownColumn();
            self::ensureCatalogGroupColumn();
            $query = DB::table('services');
            if (Schema::hasColumn('services', 'deleted_at')) {
                $query->where(function ($q) {
                    $q->whereNull('deleted_at')->orWhere('deleted_at', '!=', 1);
                });
            }
            $cols = ['id', 'service_name', 'service_icon'];
            if (Schema::hasColumn('services', 'status')) {
                $cols[] = 'status';
            }
            if (Schema::hasColumn('services', 'service_down')) {
                $cols[] = 'service_down';
            }
            if (Schema::hasColumn('services', 'sort_order')) {
                $cols[] = 'sort_order';
            }
            if (Schema::hasColumn('services', 'catalog_group')) {
                $cols[] = 'catalog_group';
            }
            $rows = [];
            foreach ($query->get($cols) as $row) {
                $rows[(int) $row->id] = $row;
            }
        } catch (\Throwable $e) {
            return $items;
        }

        $out = [];
        $seen = [];
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            $row = $rows[$id] ?? null;
            if (! $row) {
                continue;
            }
            if (isset($row->status) && (int) $row->status !== 1) {
                continue;
            }
            $out[] = self::mergeServiceCatalogItem($item, $row, $group, $fallback, $absoluteUrls);
            $seen[$id] = true;
        }

        foreach ($rows as $id => $row) {
            if (isset($seen[$id])) {
                continue;
            }
            if (isset($row->status) && (int) $row->status !== 1) {
                continue;
            }
            if (self::serviceCatalogGroup($row) !== $group) {
                continue;
            }
            $base = [
                'id' => $id,
                'name' => (string) ($row->service_name ?? 'Service'),
                'route' => 'users/services/bill-payments?id='.$id,
            ];
            if ($group === 'bbps') {
                $base['logo'] = $fallback;
            } else {
                $base['icon'] = $fallback;
                $base['type'] = 'prepaid';
            }
            $out[] = self::mergeServiceCatalogItem($base, $row, $group, $fallback, $absoluteUrls);
        }

        $out = self::excludeLockedServices($out);
        usort($out, function ($a, $b) use ($rows) {
            $ao = (int) (($rows[(int) ($a['id'] ?? 0)]->sort_order ?? $a['id'] ?? 0));
            $bo = (int) (($rows[(int) ($b['id'] ?? 0)]->sort_order ?? $b['id'] ?? 0));
            return $ao <=> $bo;
        });

        return $out;
    }

    public static function serviceCatalogGroup($row): string
    {
        $group = strtolower(trim((string) ($row->catalog_group ?? '')));
        if (in_array($group, ['recharge', 'bbps'], true)) {
            return $group;
        }
        foreach (config('recharge_services.recharge', []) as $item) {
            if ((int) ($item['id'] ?? 0) === (int) ($row->id ?? 0)) {
                return 'recharge';
            }
        }

        return 'bbps';
    }

    public static function ensureCatalogGroupColumn(): void
    {
        try {
            if (! Schema::hasTable('services')) {
                return;
            }
            if (! Schema::hasColumn('services', 'catalog_group')) {
                Schema::table('services', function ($table) {
                    $table->string('catalog_group', 20)->nullable();
                });
            }
            $rechargeIds = [];
            foreach (config('recharge_services.recharge', []) as $item) {
                $rechargeIds[] = (int) ($item['id'] ?? 0);
            }
            $rechargeIds = array_values(array_filter($rechargeIds));
            if ($rechargeIds !== []) {
                DB::table('services')->whereIn('id', $rechargeIds)->where(function ($q) {
                    $q->whereNull('catalog_group')->orWhere('catalog_group', '');
                })->update(['catalog_group' => 'recharge']);
            }
            DB::table('services')->where(function ($q) {
                $q->whereNull('catalog_group')->orWhere('catalog_group', '');
            })->update(['catalog_group' => 'bbps']);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Active catalog rows. deleted_at 1 is a soft delete and must stay hidden.
     * Keep NULL and 0 so older DTH rows are not dropped by a strict deleted_at = 0 filter.
     */
    public static function constrainNotDeleted($query, string $column = 'deleted_at')
    {
        return $query->where(function ($w) use ($column) {
            $w->where($column, 0)->orWhereNull($column);
        });
    }

    public static function providerIsDeleted($provider): bool
    {
        if (! $provider) {
            return true;
        }

        return (int) ($provider->deleted_at ?? 0) === 1;
    }

    public static function providersForApp($serviceIds): \Illuminate\Support\Collection
    {
        $serviceIds = is_array($serviceIds) ? $serviceIds : [(int) $serviceIds];
        $activeServiceIds = [];
        try {
            $q = DB::table('services')->whereIn('id', $serviceIds)->where('status', 1);
            if (Schema::hasColumn('services', 'deleted_at')) {
                $q = self::constrainNotDeleted($q);
            }
            $activeServiceIds = $q->pluck('id')->map(fn ($id) => (int) $id)->all();
        } catch (\Throwable $e) {
            $activeServiceIds = array_map('intval', $serviceIds);
        }

        if ($activeServiceIds === []) {
            return collect();
        }

        $query = DB::table('providers')
            ->whereIn('service_id', $activeServiceIds);
        if (Schema::hasColumn('providers', 'deleted_at')) {
            $query = self::constrainNotDeleted($query);
        }

        $cols = ['id', 'provider_name', 'provider_logo', 'service_id', 'status', 'provider_down'];
        if (Schema::hasColumn('providers', 'plan_sheet_image_url')) {
            $cols[] = 'plan_sheet_image_url';
        }
        foreach (['min_amount', 'max_amount', 'minium_amount', 'maxium_amount'] as $amountColumn) {
            if (Schema::hasColumn('providers', $amountColumn)) {
                $cols[] = $amountColumn;
            }
        }
        if (Schema::hasColumn('providers', 'sort_order')) {
            $query->orderBy('providers.sort_order');
        }
        $rows = $query->orderByDesc('status')->orderBy('provider_name')->get($cols);

        return self::decorateProviderLogos($rows);
    }

    public static function isUserServiceLocked($userId, $serviceId): bool
    {
        try {
            if (! Schema::hasTable('user_service_locks')) {
                return false;
            }

            return DB::table('user_service_locks')
                ->where('user_id', (int) $userId)
                ->where('service_id', (int) $serviceId)
                ->where('is_locked', 1)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function lockedServiceIds($userId): array
    {
        try {
            if (! $userId || ! Schema::hasTable('user_service_locks')) {
                return [];
            }

            return DB::table('user_service_locks')
                ->where('user_id', (int) $userId)
                ->where('is_locked', 1)
                ->pluck('service_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function excludeLockedServices(array $out): array
    {
        $uid = \Session::get('user_id');
        if (! $uid) {
            return $out;
        }
        $locked = self::lockedServiceIds($uid);
        if ($locked === []) {
            return $out;
        }

        return array_values(array_filter($out, function ($item) use ($locked) {
            return ! in_array((int) ($item['id'] ?? 0), $locked, true);
        }));
    }

    private static function mergeServiceCatalogItem(array $item, $row, string $group, string $fallback, bool $absoluteUrls): array
    {
        if ($row) {
            $name = trim((string) ($row->service_name ?? ''));
            if ($name !== '') {
                $item['name'] = $name;
            }
            $icon = trim((string) ($row->service_icon ?? ''));
            if ($icon !== '') {
                $path = self::serviceIconRelativePath($icon, $fallback);
                if ($group === 'bbps') {
                    $item['logo'] = $path;
                } else {
                    $item['icon'] = $path;
                }
            }
        }

        $relative = $group === 'bbps'
            ? self::serviceIconRelativePath($item['logo'] ?? '', $fallback)
            : self::serviceIconRelativePath($item['icon'] ?? '', $fallback);
        $url = self::servicePublicUrl($relative, $fallback);
        $item['icon_url'] = $url;
        $item['logo_url'] = $url;
        $item['status'] = $row ? (int) ($row->status ?? 1) : 1;
        $item['service_down'] = $row ? (int) ($row->service_down ?? 0) : 0;
        $item['catalog_group'] = $row ? self::serviceCatalogGroup($row) : $group;
        if ($absoluteUrls) {
            if ($group === 'bbps') {
                $item['logo'] = $url;
            } else {
                $item['icon'] = $url;
            }
        }

        return $item;
    }

    public static function commissionFieldsForRole($row, $roleId): array
    {
        $roleId = (int) $roleId;
        $pick = function ($type, $value) {
            $type = trim((string) ($type ?? ''));
            if ($type === '0') {
                $type = '';
            }
            if ($value === null || $value === '') {
                return [$type, ''];
            }

            return [$type, (string) $value];
        };

        if ($roleId === 3) {
            [$type, $value] = $pick($row->ap_amount_type ?? null, $row->ap_amount_value ?? null);
            if ($type === '') {
                return $pick($row->rt_amount_type ?? null, $row->rt_amount_value ?? null);
            }

            return [$type, $value];
        }
        if ($roleId === 6) {
            return $pick($row->rt_amount_type ?? null, $row->rt_amount_value ?? null);
        }
        if ($roleId === 5) {
            return $pick($row->dt_amount_type ?? null, $row->dt_amount_value ?? null);
        }
        if ($roleId === 4) {
            return $pick($row->md_amount_type ?? null, $row->md_amount_value ?? null);
        }
        if ($roleId === 2) {
            return $pick($row->wt_amount_type ?? null, $row->wt_amount_value ?? null);
        }

        return ['', ''];
    }

    public static function operatorAmountLimits($provider): array
    {
        $min = 1.0;
        $max = 10000.0;
        if (isset($provider->min_amount) && is_numeric($provider->min_amount) && (float) $provider->min_amount > 0) {
            $min = (float) $provider->min_amount;
        } elseif (isset($provider->minium_amount) && is_numeric($provider->minium_amount) && (float) $provider->minium_amount > 0) {
            $min = (float) $provider->minium_amount;
        }
        if (isset($provider->max_amount) && is_numeric($provider->max_amount) && (float) $provider->max_amount > 0) {
            $max = (float) $provider->max_amount;
        } elseif (isset($provider->maxium_amount) && is_numeric($provider->maxium_amount) && (float) $provider->maxium_amount > 0) {
            $max = (float) $provider->maxium_amount;
        }
        if ($max < $min) {
            $max = $min;
        }

        return ['min' => $min, 'max' => $max];
    }

    public static function operatorAmountLimitMessage($provider, $amount): ?string
    {
        if (! $provider) {
            return null;
        }
        $limits = self::operatorAmountLimits($provider);
        $value = (float) $amount;
        $name = trim((string) ($provider->provider_name ?? 'this operator'));
        if ($name === '') {
            $name = 'this operator';
        }
        $minText = rtrim(rtrim(number_format($limits['min'], 2, '.', ''), '0'), '.');
        $maxText = rtrim(rtrim(number_format($limits['max'], 2, '.', ''), '0'), '.');
        if ($value < $limits['min']) {
            return 'Minimum amount for '.$name.' is ₹'.$minText.'.';
        }
        if ($value > $limits['max']) {
            return 'Maximum amount for '.$name.' is ₹'.$maxText.'.';
        }

        return null;
    }

    public static function providerLogoUrl(?string $logo): string
    {
        return function_exists('provider_logo_url')
            ? provider_logo_url($logo)
            : (string) $logo;
    }

    public static function planSheetImageUrl(?string $stored): string
    {
        $stored = trim((string) $stored);
        if ($stored === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $stored)) {
            return $stored;
        }
        $file = basename(str_replace('\\', '/', $stored));
        if ($file === '') {
            return '';
        }
        if (is_file(public_path('plan_sheet/'.$file))) {
            return asset('plan_sheet/'.$file);
        }
        $adminHost = rtrim((string) env('ADMIN_HOST', ''), '/');
        if ($adminHost !== '') {
            return $adminHost.'/plan_sheet/'.$file;
        }

        return asset('plan_sheet/'.$file);
    }

    public static function decorateProviderLogos($rows)
    {
        return collect($rows)->map(function ($row) {
            $obj = is_object($row) ? clone $row : (object) $row;
            $file = (string) ($obj->provider_logo ?? $obj->p_logo ?? '');
            $url = self::providerLogoUrl($file);
            $obj->provider_logo = $url;
            if (isset($obj->p_logo)) {
                $obj->p_logo = $url;
            }
            $obj->provider_logo_url = $url;
            $obj->plan_sheet_image_url = self::planSheetImageUrl($obj->plan_sheet_image_url ?? '');
            $obj->provider_down = (int) ($obj->provider_down ?? 0);
            $limits = self::operatorAmountLimits($obj);
            $obj->min_amount = $limits['min'];
            $obj->max_amount = $limits['max'];
            $isDth = (int) ($obj->service_id ?? 0) === 2;
            $obj->number_label = $isDth ? 'DTH Customer ID' : 'Mobile Number';
            $obj->number_param = $isDth ? 'customer_id' : 'number';
            $userId = 0;
            try {
                $userId = (int) (Session::get('user_id') ?? 0);
            } catch (\Throwable $e) {
                $userId = 0;
            }
            if ($userId <= 0) {
                try {
                    $userId = (int) (request()->input('user_id') ?? 0);
                } catch (\Throwable $e) {
                    $userId = 0;
                }
            }
            $obj->user_down = ($userId > 0 && self::isProviderDownForUser($obj->id ?? 0, $userId)) ? 1 : 0;

            return $obj;
        })->values();
    }

}

if (! function_exists('user_company')) {
    function user_company(): ?object
    {
        static $company = false;
        if ($company !== false) {
            return $company;
        }

        $hosts = [];
        try {
            $hosts[] = request()->getHttpHost();
            $hosts[] = request()->getHost();
        } catch (\Throwable $e) {
        }
        $hosts[] = $_SERVER['HTTP_HOST'] ?? null;
        $hosts[] = $_SERVER['SERVER_NAME'] ?? null;
        $hosts = array_values(array_unique(array_filter($hosts)));

        foreach ($hosts as $host) {
            $row = \Illuminate\Support\Facades\DB::table('companies')->where('status', '1')->where('domain', $host)->first();
            if ($row) {
                $company = $row;
                return $company;
            }
            $bare = explode(':', (string) $host)[0];
            if ($bare !== $host) {
                $row = \Illuminate\Support\Facades\DB::table('companies')->where('status', '1')->where('domain', $bare)->first();
                if ($row) {
                    $company = $row;
                    return $company;
                }
            }
            $row = \Illuminate\Support\Facades\DB::table('companies')->where('status', '1')->where('domain', 'like', $bare . '%')->first();
            if ($row) {
                $company = $row;
                return $company;
            }
        }

        $company = \Illuminate\Support\Facades\DB::table('companies')->where('status', '1')->first();
        return $company;
    }
}

if (! function_exists('report_period_balances')) {
    /**
     * Wallet at the start and end of a report date range.
     * Opening is the first row's opening balance. If the day has no rows,
     * it is the last closing balance before that day.
     *
     * @return array{opening:float,closing:float}
     */
    function report_period_balances(int $userId, string $fromDt, string $toDt, string $table = 'reports'): array
    {
        $allowed = ['reports', 'backup_reports'];
        if (! in_array($table, $allowed, true)) {
            $table = 'reports';
        }

        $first = \Illuminate\Support\Facades\DB::table($table)
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$fromDt, $toDt])
            ->orderBy('id')
            ->first(['opening_balance', 'closing_balance']);

        if ($first) {
            $lastClose = \Illuminate\Support\Facades\DB::table($table)
                ->where('user_id', $userId)
                ->whereBetween('created_at', [$fromDt, $toDt])
                ->orderByDesc('id')
                ->value('closing_balance');

            return [
                'opening' => (float) $first->opening_balance,
                'closing' => (float) ($lastClose ?? $first->closing_balance),
            ];
        }

        $before = \Illuminate\Support\Facades\DB::table($table)
            ->where('user_id', $userId)
            ->where('created_at', '<', $fromDt)
            ->orderByDesc('id')
            ->value('closing_balance');

        if ($before !== null) {
            return ['opening' => (float) $before, 'closing' => (float) $before];
        }

        $wallet = (float) \Illuminate\Support\Facades\DB::table('users')->where('id', $userId)->value('wallet_balance');

        return ['opening' => $wallet, 'closing' => $wallet];
    }
}

if (! function_exists('report_opening_banner')) {
    function report_opening_banner(int $userId, string $fromDt, string $toDt, string $table = 'reports'): string
    {
        $balances = report_period_balances($userId, $fromDt, $toDt, $table);
        $open = number_format($balances['opening'], 2);
        $close = number_format($balances['closing'], 2);

        return '<div class="alert alert-light border py-2 mb-3"><strong>Opening balance:</strong> ₹ '.$open.' &nbsp;&nbsp; <strong>Closing balance:</strong> ₹ '.$close.'</div>';
    }
}

if (! function_exists('user_build_serial')) {
    /**
     * Visible deploy marker on user auth pages. Bump on each production release.
     */
    function user_build_serial(): string
    {
        return '20261212-WEB-043';
    }
}

if (! function_exists('website_page')) {
    function website_page(string $slug): ?object
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('website_pages')) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::table('website_pages')->where('slug', $slug)->first();
    }
}

if (! function_exists('website_page_text')) {
    function website_page_text(?object $page, string $field = 'body'): string
    {
        if (!$page) {
            return '';
        }

        return trim((string) ($page->{$field} ?? ''));
    }
}

if (! function_exists('website_media_url')) {
    function website_media_url(?string $filename): ?string
    {
        if (empty($filename)) {
            return null;
        }

        $base = rtrim((string) env('ADMIN_HOST', ''), '/');
        if ($base === '') {
            $base = rtrim(url('/admin'), '/');
        }

        return $base.'/website_media/'.rawurlencode(basename($filename));
    }
}

if (! function_exists('website_media_items')) {
    function website_media_items(string $kind): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('website_media')) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::table('website_media')
            ->where('kind', $kind)
            ->where('status', 1)
            ->where('deleted_at', '!=', 1)
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get()
            ->all();
    }
}

if (! function_exists('website_popup_ensure_columns')) {
    function website_popup_ensure_columns(): void
    {
        static $done = false;
        if ($done || ! \Illuminate\Support\Facades\Schema::hasTable('website_media')) {
            return;
        }
        $done = true;

        $columns = [
            'audience' => function ($table) {
                $table->string('audience', 20)->default('both');
            },
            'starts_at' => function ($table) {
                $table->dateTime('starts_at')->nullable();
            },
            'ends_at' => function ($table) {
                $table->dateTime('ends_at')->nullable();
            },
            'show_mode' => function ($table) {
                $table->string('show_mode', 20)->default('session');
            },
            'button_text' => function ($table) {
                $table->string('button_text', 80)->nullable();
            },
        ];

        foreach ($columns as $name => $add) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('website_media', $name)) {
                continue;
            }
            try {
                \Illuminate\Support\Facades\Schema::table('website_media', $add);
            } catch (\Throwable $e) {
                // Display still works for older rows when a column cannot be added.
            }
        }
    }
}

if (! function_exists('popup_payload')) {
    /**
     * @return array{id: int, title: string, message: string, image_url: ?string, link_url: string, button_text: string, show_mode: string, audience: string}|null
     */
    function popup_payload(?object $row): ?array
    {
        if (! $row) {
            return null;
        }

        $title = trim((string) ($row->title ?? ''));
        $message = trim((string) ($row->body ?? ''));
        $image = website_media_url($row->image ?? null);
        if (! $image && $title === '' && $message === '') {
            return null;
        }

        $showMode = isset($row->show_mode) ? (string) $row->show_mode : 'session';
        if (! in_array($showMode, ['session', 'daily', 'always'], true)) {
            $showMode = 'session';
        }
        $audience = isset($row->audience) ? (string) $row->audience : 'both';
        if (! in_array($audience, ['website', 'app', 'both'], true)) {
            $audience = 'both';
        }

        return [
            'id' => (int) $row->id,
            'title' => $title,
            'message' => $message,
            'image_url' => $image,
            'link_url' => trim((string) ($row->link_url ?? '')),
            'button_text' => trim((string) ($row->button_text ?? '')),
            'show_mode' => $showMode,
            'audience' => $audience,
        ];
    }
}

if (! function_exists('active_popup_for')) {
    function active_popup_for(string $channel): ?array
    {
        website_popup_ensure_columns();
        $now = \Carbon\Carbon::now();

        foreach (website_media_items('popup') as $row) {
            $audience = isset($row->audience) ? (string) $row->audience : 'both';
            if ($audience !== 'both' && $audience !== $channel) {
                continue;
            }
            if (! empty($row->starts_at ?? null) && \Carbon\Carbon::parse($row->starts_at)->gt($now)) {
                continue;
            }
            if (! empty($row->ends_at ?? null) && \Carbon\Carbon::parse($row->ends_at)->lt($now)) {
                continue;
            }
            $payload = popup_payload($row);
            if ($payload) {
                return $payload;
            }
        }

        return null;
    }
}

if (! function_exists('website_active_popup')) {
    /**
     * Popup for the public website and the retailer portal.
     */
    function website_active_popup(): ?array
    {
        return active_popup_for('website');
    }
}

if (! function_exists('app_active_popup')) {
    /**
     * Active Popup Master row for the retailer mobile app.
     * Image or message is enough to show it.
     *
     * @return array{id: int, title: string, message: string, image_url: ?string, link_url: string, button_text: string, show_mode: string, audience: string}|null
     */
    function app_active_popup(): ?array
    {
        return active_popup_for('app');
    }
}


if (! function_exists('admin_slider_image_url')) {
    /**
     * Public slider image URL served from the admin app.
     */
    function admin_slider_image_url(?string $filename): ?string
    {
        if (empty($filename)) {
            return null;
        }

        $base = rtrim((string) env('ADMIN_HOST', ''), '/');
        if ($base === '') {
            $base = rtrim(url('/admin'), '/');
        }

        return $base.'/slider_image/'.rawurlencode(basename($filename));
    }
}

if (! function_exists('report_status_html')) {
    function report_status_html($status, $id = null): string
    {
        $raw = trim((string) $status);
        $key = strtolower($raw);
        $label = $raw !== '' ? strtoupper($raw) : '-';
        $cls = 'muted';

        if ($key === 'success') {
            $label = 'SUCCESS';
            $cls = 'success';
        } elseif (in_array($key, ['pending', 'under proces', 'under process', 'processing'], true)) {
            $label = 'PENDING';
            $cls = 'pending';
        } elseif (in_array($key, ['failed', 'failure'], true)) {
            $label = 'FAILURE';
            $cls = 'failure';
        } elseif (in_array($key, ['refunded', 'refund'], true)) {
            $label = 'REFUNDED';
            $cls = 'refunded';
        }

        $html = '<div class="rpt-status-wrap">';
        $html .= '<span class="rpt-status rpt-status--' . $cls . '">' . e($label) . '</span>';
        if ($id !== null && $id !== '') {
            $html .= '<span class="rpt-status-id">ID: ' . e($id) . '</span>';
        }
        $html .= '</div>';

        return $html;
    }
}

if (! function_exists('provider_logo_filename')) {
    function provider_logo_filename(?string $logo): string
    {
        $logo = trim(str_replace('\\', '/', (string) $logo));
        if ($logo === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $logo)) {
            $path = parse_url($logo, PHP_URL_PATH) ?: '';

            return basename($path);
        }

        return basename($logo);
    }
}

if (! function_exists('provider_logo_url')) {
    function provider_logo_url(?string $logo): string
    {
        $file = provider_logo_filename($logo);
        if ($file === '') {
            return asset('service_icon/mobile_1.png');
        }

        foreach (['provider_logo', 'bank_logo'] as $folder) {
            if (is_file(public_path($folder.'/'.$file))) {
                return asset($folder.'/'.$file);
            }
        }

        $adminHost = rtrim((string) env('ADMIN_HOST', ''), '/');
        if ($adminHost !== '') {
            return $adminHost.'/provider_logo/'.$file;
        }

        return asset('provider_logo/'.$file);
    }
}

if (! function_exists('email_brand')) {
    function email_brand(): array
    {
        $company = null;
        try {
            $host = '';
            try {
                $host = (string) request()->getHost();
            } catch (\Throwable $e) {
            }
            $query = DB::table('companies')->where('status', '1');
            if ($host !== '') {
                $company = (clone $query)->where('domain', $host)->first();
            }
            $company = $company ?: $query->first();
        } catch (\Throwable $e) {
        }

        $name = $company?->company_name ?: 'NETCELL PAY';
        $supportEmail = (string) ($company?->support_email ?? '');
        $supportPhone = (string) ($company?->support_number ?? '');
        $domain = (string) ($company?->domain ?: 'netcellpay.in');
        $website = $domain;
        if ($website !== '' && ! preg_match('#^https?://#i', $website)) {
            $website = 'https://'.$website;
        }

        $logo = '';
        $logoFile = (string) ($company?->company_logo ?? '');
        if ($logoFile !== '') {
            $adminHost = rtrim((string) env('ADMIN_HOST', ''), '/');
            if ($adminHost !== '') {
                $logo = $adminHost.'/company_logo/'.ltrim($logoFile, '/');
            }
        }

        return [
            'name' => $name,
            'logo' => $logo,
            'support_email' => $supportEmail,
            'support_phone' => $supportPhone,
            'website' => $website,
            'year' => date('Y'),
        ];
    }
}

if (! function_exists('email_body_html')) {
    function email_body_html(?string $msg): string
    {
        $msg = trim((string) $msg);
        if ($msg === '') {
            return '';
        }

        if ($msg !== strip_tags($msg)) {
            return preg_replace('#<(script|iframe|object|embed)[^>]*>.*?</\1>#is', '', $msg) ?: '';
        }

        $html = nl2br(e($msg), false);
        $html = preg_replace(
            '/(OTP(?:\s*(?:is|:|-))?\s*)(\d{4,8})/i',
            '$1<span style="display:inline-block;margin:10px 0;padding:12px 20px;border-radius:14px;background:#f4f1ff;border:1px solid #ddd8ff;color:#34308f;font-size:26px;font-weight:800;letter-spacing:6px;line-height:1;">$2</span>',
            $html,
            1
        );

        return $html;
    }
}

