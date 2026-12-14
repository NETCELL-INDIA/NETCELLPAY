<?php

return [
    // Public gateway origin. Merchant key and webhook secret stay server-side.
    'base_url' => rtrim((string) env('YOUPI_BASE_URL', 'https://netcellupi.in'), '/'),
    'merchant_id' => (string) env('YOUPI_MERCHANT_ID', ''),
    'merchant_key' => (string) env('YOUPI_MERCHANT_KEY', ''),
    'webhook_secret' => (string) env('YOUPI_WEBHOOK_SECRET', ''),
];
