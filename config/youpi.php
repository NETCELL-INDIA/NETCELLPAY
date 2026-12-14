<?php

$netcell = static function (string $name, string $default = ''): string {
    $value = env('NETCELL_PG_'.$name);
    if (! is_string($value) || trim($value) === '') {
        $value = env('YOUPI_'.$name, $default);
    }

    return (string) $value;
};

return [
    // NETCELL-PG at https://netcellupi.in. Key and webhook secret stay server-side.
    'base_url' => rtrim($netcell('BASE_URL', 'https://netcellupi.in'), '/'),
    'merchant_id' => $netcell('MERCHANT_ID'),
    'merchant_key' => $netcell('MERCHANT_KEY'),
    'webhook_secret' => $netcell('WEBHOOK_SECRET'),
];
