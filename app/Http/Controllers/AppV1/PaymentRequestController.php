<?php

namespace App\Http\Controllers\AppV1;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PaymentRequestController extends Controller
{
    /**
     * App: save UTR after QR / UPI / bank transfer.
     * Stays Pending until an admin approves it. Does not credit the wallet.
     */
    public function store(Request $request)
    {
        $stopped = \App\Services\SystemSettingService::blockedMessage();
        if ($stopped) {
            return response()->json(['type' => 'error', 'success' => false, 'message' => $stopped]);
        }

        $userId = (int) $request->input('user_id');
        $user = DB::table('users')->where('id', $userId)->whereNotIn('role_id', [1, 2])->first();
        if (! $user) {
            return response()->json(['type' => 'error', 'success' => false, 'message' => 'Login details were not found.']);
        }

        $amount = (float) $request->input('amount');
        $utr = trim((string) (
            $request->input('transaction_number')
            ?: $request->input('utr_number')
            ?: $request->input('txn_id')
            ?: $request->input('reference_no')
            ?: ''
        ));
        $mode = trim((string) ($request->input('payment_mode') ?: $request->input('transfer_mode') ?: 'UPI'));
        $remark = trim((string) ($request->input('remark') ?: ('Wallet top-up UTR: '.$utr)));
        $orderHint = trim((string) ($request->input('order_id') ?: ''));

        if ($amount < 1) {
            return response()->json(['type' => 'error', 'success' => false, 'message' => 'Enter a valid amount.']);
        }
        if (strlen($utr) < 6) {
            return response()->json(['type' => 'error', 'success' => false, 'message' => 'Enter a valid UTR / reference number.']);
        }

        $dup = DB::table('fund_requests')
            ->where('transaction_number', $utr)
            ->whereIn('status', ['Pending', 'Transferred'])
            ->exists();
        if ($dup) {
            return response()->json([
                'type' => 'error',
                'success' => false,
                'message' => 'This UTR / reference is already used.',
            ]);
        }

        $bankId = (int) ($request->input('bank_id') ?: 0);
        if ($bankId <= 0) {
            $bankId = $this->defaultBankId();
        }

        $isQr = stripos($mode, 'qr') !== false;
        $isUpi = $isQr || stripos($mode, 'upi') !== false;

        DB::beginTransaction();
        try {
            $pending = null;
            if ($orderHint !== '') {
                $pending = DB::table('fund_requests')
                    ->where('order_id', $orderHint)
                    ->where('user_id', $user->id)
                    ->where('status', 'Pending')
                    ->first();
            }
            if (! $pending) {
                $pending = DB::table('fund_requests')
                    ->where('user_id', $user->id)
                    ->where('status', 'Pending')
                    ->where('amount', $amount)
                    ->where(function ($q) {
                        $q->whereIn('upi', [1, 2])
                            ->orWhere('transfer_mode', 'like', '%UPI%')
                            ->orWhere('transfer_mode', 'like', '%QR%');
                    })
                    ->where(function ($q) {
                        $q->whereNull('transaction_number')->orWhere('transaction_number', '');
                    })
                    ->orderByDesc('id')
                    ->first();
            }

            $orderId = $pending->order_id ?? ('FND'.date('YmdHis').rand(11111, 999999));
            $now = Carbon::now();

            if ($pending) {
                DB::table('fund_requests')->where('id', $pending->id)->update([
                    'transaction_number' => $utr,
                    'remark' => mb_substr($remark, 0, 250),
                    'updated_at' => $now,
                ]);
            } else {
                $row = [
                    'user_id' => $user->id,
                    'request_to' => 1,
                    'bank_id' => $bankId,
                    'amount' => $amount,
                    'request_date' => $now,
                    'status' => 'Pending',
                    'transfer_mode' => $mode !== '' ? $mode : 'Bank',
                    'transaction_number' => $utr,
                    'remark' => mb_substr($remark, 0, 250),
                    'slip_image' => 'slip_image.png',
                    'order_id' => $orderId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (Schema::hasColumn('fund_requests', 'upi')) {
                    $row['upi'] = $isQr ? 2 : ($isUpi ? 1 : 0);
                }
                DB::table('fund_requests')->insert($row);
            }

            DB::commit();

            return response()->json([
                'type' => 'success',
                'success' => true,
                'message' => 'Payment request submitted. Wallet will update after admin approval.',
                'data' => [
                    'order_id' => $orderId,
                    'status' => 'Pending',
                    'amount' => $amount,
                    'transaction_number' => $utr,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'type' => 'error',
                'success' => false,
                'message' => 'Could not process payment request. Try again.',
            ]);
        }
    }

    private function defaultBankId(): int
    {
        if (! Schema::hasTable('banks')) {
            return 1;
        }
        $id = (int) DB::table('banks')
            ->where('user_id', 1)
            ->where('status', 1)
            ->where('deleted_at', '!=', 1)
            ->orderByDesc('id')
            ->value('id');

        return $id > 0 ? $id : 1;
    }
}
