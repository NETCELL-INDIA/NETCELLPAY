<?php

namespace App\Services;

class ApiPartnerDocs
{
    public static function version(): array
    {
        return [
            'name' => 'API Partner V1',
            'path' => '/api/ApiPartner/V1',
            'method' => 'GET',
            'note' => 'V1 is the only partner API. There is no V2. Requests are query strings, not a JSON body.',
        ];
    }

    public static function errors(): array
    {
        return [
            ['message' => 'invaild api key', 'when' => 'api_key is missing from a user or belongs to admin.'],
            ['message' => 'API is disabled', 'when' => 'API access is turned off. Website login still works.'],
            ['message' => 'api secret is required', 'when' => 'An API secret was generated and api_secret was not sent.'],
            ['message' => 'invaild api secret', 'when' => 'api_secret does not match.'],
            ['message' => 'ip not approved, contact admin to approve your ip', 'when' => 'Whitelist is blank, 0.0.0.0, or 1.1.1.1.'],
            ['message' => 'invaild ip address your ip is', 'when' => 'Caller IP is not in the whitelist.'],
            ['message' => 'request order id already exists.', 'when' => 'The same request_order_id was already used.'],
            ['message' => 'This service is locked for your account.', 'when' => 'That bill service is locked.'],
            ['message' => 'Duplicate recharge blocked', 'when' => 'Same number, amount and operator is pending or inside the success interval. type is error and duplicate_check_status is BLOCKED.'],
        ];
    }

    public static function samples(): array
    {
        return [
            'request' => [
                'api_key' => 'YOUR_API_KEY',
                'number' => '9876543210',
                'amount' => '10',
                'provider_id' => '1',
                'service_id' => '1',
                'request_order_id' => 'REQ-UNIQUE-1',
            ],
            'balance' => [
                'type' => 'success',
                'message' => 'Get sucessfuly',
                'balance' => 1250.5,
            ],
            'recharge' => [
                'number' => '9876543210',
                'status' => 'Success',
                'amount' => 10,
                'order_id' => 'RC20260817111918870042258',
                'request_order_id' => 'REQ-UNIQUE-1',
                'operator_id' => 'OP123',
                'type' => 'success',
                'remark' => 'Success',
                'message' => 'Success',
                'commission' => 0,
                'balance' => 1240.5,
            ],
            'error' => [
                'type' => 'error',
                'message' => 'invaild api key',
            ],
            'sandbox' => [
                'type' => 'success',
                'mode' => 'sandbox',
                'message' => 'Sandbox test only. Wallet was not debited and no recharge was sent.',
                'status' => 'Success',
                'operator_id' => 'SANDBOX',
            ],
        ];
    }

    public static function codes(string $baseUrl): array
    {
        $base = rtrim($baseUrl, '/');

        return [
            'PHP' => <<<PHP
<?php
\$base = '{$base}';
\$query = http_build_query([
    'api_key' => 'YOUR_API_KEY',
    // 'api_secret' => 'YOUR_API_SECRET', // only after you generate one
    'number' => '9876543210',
    'amount' => '10',
    'provider_id' => '1',
    'service_id' => '1',
    'request_order_id' => 'REQ'.date('YmdHis'),
]);
\$json = file_get_contents(\$base.'/Recharge?'.\$query);
\$data = json_decode(\$json, true);
PHP,
            'Laravel' => <<<'PHP'
use Illuminate\Support\Facades\Http;

$response = Http::timeout(40)->get(rtrim(config('services.netcell.base'), '/').'/Recharge', [
    'api_key' => config('services.netcell.key'),
    // 'api_secret' => config('services.netcell.secret'),
    'number' => '9876543210',
    'amount' => '10',
    'provider_id' => '1',
    'service_id' => '1',
    'request_order_id' => 'REQ'.now()->format('YmdHis'),
]);
$data = $response->json();
PHP,
            'Node.js' => <<<JS
const base = '{$base}';
const params = new URLSearchParams({
  api_key: 'YOUR_API_KEY',
  number: '9876543210',
  amount: '10',
  provider_id: '1',
  service_id: '1',
  request_order_id: 'REQ' + Date.now()
});
const res = await fetch(base + '/Recharge?' + params.toString());
const data = await res.json();
JS,
            'Python' => <<<PY
import requests, time
base = "{$base}"
params = {
    "api_key": "YOUR_API_KEY",
    "number": "9876543210",
    "amount": "10",
    "provider_id": "1",
    "service_id": "1",
    "request_order_id": "REQ" + str(int(time.time())),
}
data = requests.get(base + "/Recharge", params=params, timeout=40).json()
PY,
            'Android' => <<<KT
// Partner API is GET. Do not use the retailer app login API.
val base = "{$base}"
val url = base + "/Recharge?api_key=YOUR_API_KEY" +
    "&number=9876543210&amount=10&provider_id=1&service_id=1" +
    "&request_order_id=REQ" + System.currentTimeMillis()
val request = Request.Builder().url(url).get().build()
val body = OkHttpClient().newCall(request).execute().body?.string()
KT,
        ];
    }

    public static function postman(string $baseUrl): array
    {
        $base = rtrim($baseUrl, '/');
        $item = function (string $name, string $path, array $query) {
            $rows = [];
            foreach ($query as $key => $value) {
                $row = ['key' => $key, 'value' => $value];
                if ($key === 'api_secret') {
                    $row['disabled'] = true;
                    $row['description'] = 'Enable only after you generate an API secret.';
                }
                $rows[] = $row;
            }

            return [
                'name' => $name,
                'request' => [
                    'method' => 'GET',
                    'header' => [],
                    'url' => [
                        'raw' => '{{base_url}}/'.$path,
                        'host' => ['{{base_url}}'],
                        'path' => [$path],
                        'query' => $rows,
                    ],
                ],
            ];
        };

        return [
            'info' => [
                'name' => 'NETCELL PAY API Partner V1',
                '_postman_id' => 'netcell-pay-api-partner-v1',
                'description' => 'GET query API. Put your key in the api_key variable. Leave api_secret disabled until you generate one. Production debits the wallet. Sandbox does not.',
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'variable' => [
                ['key' => 'base_url', 'value' => $base],
                ['key' => 'api_key', 'value' => ''],
                ['key' => 'api_secret', 'value' => ''],
            ],
            'item' => [
                $item('Balance', 'Balance', ['api_key' => '{{api_key}}', 'api_secret' => '{{api_secret}}']),
                $item('Recharge', 'Recharge', [
                    'api_key' => '{{api_key}}',
                    'api_secret' => '{{api_secret}}',
                    'number' => '9876543210',
                    'amount' => '10',
                    'provider_id' => '1',
                    'service_id' => '1',
                    'request_order_id' => 'REQ-UNIQUE-1',
                ]),
                $item('Recharge Status', 'RechargeStatus', [
                    'api_key' => '{{api_key}}',
                    'api_secret' => '{{api_secret}}',
                    'request_order_id' => 'REQ-UNIQUE-1',
                ]),
                $item('Recharge Complaint', 'RechargeComplaint', [
                    'api_key' => '{{api_key}}',
                    'api_secret' => '{{api_secret}}',
                    'order_id' => 'RC_ORDER_ID',
                    'subject' => 'Wrong recharge',
                ]),
                $item('Bill Fetch', 'BillFetch', [
                    'api_key' => '{{api_key}}',
                    'api_secret' => '{{api_secret}}',
                    'provider_id' => '10',
                    'service_id' => '5',
                    'number' => '1234567890',
                ]),
                $item('Bill Pay', 'BillPay', [
                    'api_key' => '{{api_key}}',
                    'api_secret' => '{{api_secret}}',
                    'number' => '1234567890',
                    'amount' => '100',
                    'provider_id' => '10',
                    'service_id' => '5',
                    'request_order_id' => 'BILL-UNIQUE-1',
                ]),
                $item('Bill Status', 'BillStatus', [
                    'api_key' => '{{api_key}}',
                    'api_secret' => '{{api_secret}}',
                    'request_order_id' => 'BILL-UNIQUE-1',
                ]),
            ],
        ];
    }
}
