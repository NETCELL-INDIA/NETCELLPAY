<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$host = (string) config('database.connections.mysql.host');
$name = (string) config('database.connections.mysql.database');
if ($host !== '127.0.0.1' || $name !== 'netcell_recharge') {
    fwrite(STDERR, 'refusing '.$host.'/'.$name);
    exit(2);
}

$action = (string) ($argv[1] ?? '');
$id = (int) ($argv[2] ?? 0);
$statusFile = (string) ($argv[3] ?? '');
if ($statusFile !== '') {
    file_put_contents($statusFile, 'started');
}

try {
    if ($action === 'refund') {
        $result = \helpers::refund_row($id);
    } elseif ($action === 'commission') {
        \helpers::SetCommission($id);
        $result = 1;
    } else {
        throw new RuntimeException('Unknown action');
    }
    $payload = json_encode(['ok' => true, 'result' => $result]);
    if ($statusFile !== '') {
        file_put_contents($statusFile, 'done '.$payload);
    }
    echo $payload;
} catch (Throwable $e) {
    $payload = json_encode(['ok' => false, 'error' => $e->getMessage()]);
    if ($statusFile !== '') {
        file_put_contents($statusFile, 'done '.$payload);
    }
    echo $payload;
    exit(1);
}
