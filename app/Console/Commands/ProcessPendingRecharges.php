<?php

namespace App\Console\Commands;

use App\Services\PendingRechargeStatusService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessPendingRecharges extends Command
{
    protected $signature = 'process_pending_recharges';

    protected $description = 'Status-check stuck Pending recharges (never resend recharge URL)';

    public function handle(): int
    {
        // Do NOT call ProcessRecharge / RunApi here — resending the recharge URL
        // causes supplier "previous transaction status could not be verified".
        $rows = DB::table('reports')
            ->whereIn('transaction_type', ['Recharge', 'Bill Pay'])
            ->whereIn('status', ['Pending', 'Under Process', 'Under Proces', 'Processing'])
            ->where('created_at', '<=', Carbon::now()->subSeconds(20))
            ->where('created_at', '>=', Carbon::now()->subHours(24))
            ->whereNotNull('api_id')
            ->where('api_id', '>', 0)
            ->orderBy('id')
            ->limit(25)
            ->get(['id']);

        $done = 0;
        foreach ($rows as $row) {
            try {
                $result = PendingRechargeStatusService::checkOne((int) $row->id);
                if (! empty($result['ok'])) {
                    $done++;
                }
            } catch (\Throwable $e) {
                try {
                    DB::table('apilogs')->insert([
                        'url' => 'process_pending_recharges',
                        'modal' => 'PendingRechargeStatusService',
                        'txnid' => (string) $row->id,
                        'header' => json_encode([]),
                        'request' => json_encode(['report_id' => $row->id]),
                        'response' => 'cron status-check failed',
                        'created_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]);
                } catch (\Throwable $ignored) {
                }
            }
        }

        $this->info('Status-checked '.count($rows).' pending recharge(s); '.$done.' responded.');

        return 0;
    }
}
