<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserTransactionController extends Controller
{
    public function index()
    {
        return view('admin.users.transactions');
    }

    public function lookup(Request $request)
    {
        $mobile = preg_replace('/\D+/', '', (string) $request->input('mobile', ''));
        if (strlen($mobile) > 10) {
            $mobile = substr($mobile, -10);
        }
        if (strlen($mobile) !== 10) {
            return response()->json([
                'type' => 'error',
                'message' => 'Enter the 10-digit user mobile number.',
            ]);
        }

        $user = DB::table('users as u')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->leftJoin('users as parent', 'parent.id', '=', 'u.parent_id')
            ->leftJoin('schemes as s', 's.id', '=', 'u.scheme_id')
            ->where('u.mobile_number', $mobile)
            ->orderByRaw('CASE WHEN u.deleted_at IS NULL OR u.deleted_at = 0 THEN 0 ELSE 1 END')
            ->orderByDesc('u.id')
            ->first([
                'u.id',
                'u.outlet_name',
                'u.first_name',
                'u.last_name',
                'u.mobile_number',
                'u.wallet_balance',
                'u.status',
                'u.role_id',
                'u.created_at',
                'r.role_name',
                's.scheme_name',
                'parent.outlet_name as parent_outlet',
                'parent.first_name as parent_first_name',
                'parent.last_name as parent_last_name',
                'parent.mobile_number as parent_mobile',
            ]);

        if (! $user) {
            return response()->json([
                'type' => 'error',
                'message' => 'No user found for '.$mobile.'.',
            ]);
        }

        $totals = DB::table('reports')
            ->where('user_id', $user->id)
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN fund_type = 'Credit' AND status = 'Success' THEN amount ELSE 0 END), 0) as credit_total,
                COALESCE(SUM(CASE WHEN fund_type = 'Debit' AND status = 'Success' THEN amount ELSE 0 END), 0) as debit_total
            ")
            ->first();

        $rows = DB::table('reports as rep')
            ->leftJoin('providers as pr', 'pr.id', '=', 'rep.provider_id')
            ->where('rep.user_id', $user->id)
            ->orderByDesc('rep.id')
            ->limit(200)
            ->get([
                'rep.id',
                'rep.created_at',
                'rep.transaction_date',
                'rep.order_id',
                'rep.transaction_type',
                'rep.fund_type',
                'rep.number',
                'rep.amount',
                'rep.total_amount',
                'rep.commission',
                'rep.opening_balance',
                'rep.closing_balance',
                'rep.status',
                'rep.remark',
                'pr.provider_name',
            ]);

        $refundedByOrder = $this->refundedAmountByOrder((int) $user->id, $rows->pluck('order_id')->filter()->unique()->values()->all());

        $parentName = trim((string) (($user->parent_outlet ?: trim(($user->parent_first_name ?? '').' '.($user->parent_last_name ?? '')))));
        $name = trim((string) ($user->outlet_name ?: trim(($user->first_name ?? '').' '.($user->last_name ?? ''))));

        return response()->json([
            'type' => 'success',
            'user' => [
                'id' => (int) $user->id,
                'name' => $name !== '' ? $name : 'User #'.$user->id,
                'mobile' => (string) $user->mobile_number,
                'role' => (string) ($user->role_name ?: '-'),
                'parent' => $parentName !== '' ? $parentName.($user->parent_mobile ? ' ('.$user->parent_mobile.')' : '') : '-',
                'scheme' => (string) ($user->scheme_name ?: '-'),
                'status' => (string) $user->status === '1' || (int) $user->status === 1 ? 'Active' : 'Deactive',
                'wallet' => number_format((float) $user->wallet_balance, 2, '.', ''),
                'joined' => $user->created_at ? Carbon::parse($user->created_at)->format('d-m-Y') : '-',
            ],
            'summary' => [
                'count' => (int) ($totals->total_count ?? 0),
                'credit' => number_format((float) ($totals->credit_total ?? 0), 2, '.', ''),
                'debit' => number_format((float) ($totals->debit_total ?? 0), 2, '.', ''),
                'shown' => $rows->count(),
            ],
            'data' => $rows->map(function ($row) use ($refundedByOrder) {
                $when = $row->created_at ?: $row->transaction_date;
                $statusKey = strtolower(trim((string) $row->status));
                $isFailedRecharge = in_array($statusKey, ['failed', 'failure', 'refunded'], true)
                    && in_array((string) $row->transaction_type, ['Recharge', 'Bill Pay', 'Bill Payment'], true)
                    && strcasecmp((string) $row->fund_type, 'Debit') === 0;
                $refunded = round((float) ($refundedByOrder[$row->order_id] ?? 0), 2);
                $refundText = '';
                $canRefund = false;
                $displayStatus = (string) ($row->status ?: '-');
                $typeKey = strtolower(trim((string) $row->transaction_type));
                if ($statusKey === 'success' && $typeKey === 'refund') {
                    $displayStatus = 'Refunded';
                } elseif ($statusKey === 'success' && $typeKey === 'refund reverse') {
                    $displayStatus = 'Reversed';
                }
                if ($isFailedRecharge) {
                    if ($refunded > 0) {
                        $refundText = 'Refunded ₹'.number_format($refunded, 2, '.', '');
                    } else {
                        $refundText = 'Not refunded';
                        $canRefund = \Helper::provenRechargeDebit($row) > 0;
                    }
                }

                return [
                    'id' => (int) $row->id,
                    'date' => $when ? Carbon::parse($when)->format('d-m-Y h:i A') : '-',
                    'order_id' => (string) ($row->order_id ?: ('R'.$row->id)),
                    'type' => (string) ($row->transaction_type ?: '-'),
                    'fund_type' => (string) ($row->fund_type ?: '-'),
                    'number' => (string) ($row->number ?: '-'),
                    'operator' => (string) ($row->provider_name ?: '-'),
                    'amount' => number_format((float) $row->amount, 2, '.', ''),
                    'total_amount' => number_format((float) $row->total_amount, 2, '.', ''),
                    'commission' => number_format((float) $row->commission, 2, '.', ''),
                    'opening' => number_format((float) $row->opening_balance, 2, '.', ''),
                    'closing' => number_format((float) $row->closing_balance, 2, '.', ''),
                    'status' => $displayStatus,
                    'remark' => (string) ($row->remark ?: '-'),
                    'refund_text' => $refundText,
                    'can_refund' => $canRefund,
                ];
            })->values(),
        ]);
    }

    public function creditRefund(Request $request)
    {
        $report = DB::table('reports')->where('id', (int) $request->input('report_id'))->first();
        if (! $report) {
            return response()->json(['type' => 'error', 'message' => 'Transaction not found.']);
        }
        $status = strtolower(trim((string) $report->status));
        if (! in_array($status, ['failed', 'failure', 'refunded'], true)) {
            return response()->json(['type' => 'error', 'message' => 'Only a failed recharge can be refunded.']);
        }
        if (! in_array((string) $report->transaction_type, ['Recharge', 'Bill Pay', 'Bill Payment'], true)) {
            return response()->json(['type' => 'error', 'message' => 'This row is not a recharge debit.']);
        }

        try {
            $credited = (float) \Helper::refund_row($report->id);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'type' => 'error',
                'message' => 'Could not return the amount. '.$e->getMessage(),
            ], 500);
        }
        if ($credited <= 0) {
            return response()->json([
                'type' => 'error',
                'message' => 'Wallet was not refunded. It is already refunded, or this recharge did not debit the wallet.',
            ]);
        }

        try {
            DB::table('reports')->where('id', $report->id)->update([
                'remark' => trim((string) $report->remark.' Refunded Rs. '.number_format($credited, 2, '.', '').' to wallet'),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'type' => 'success',
            'message' => '₹'.number_format($credited, 2, '.', '').' returned to the retailer wallet.',
            'credited' => number_format($credited, 2, '.', ''),
        ]);
    }

    private function refundedAmountByOrder(int $userId, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = DB::table('reports')
            ->where('user_id', $userId)
            ->whereIn('order_id', $orderIds)
            ->whereIn('transaction_type', ['Refund', 'Refund Reverse'])
            ->where('status', 'Success')
            ->get(['order_id', 'transaction_type', 'amount', 'total_amount', 'opening_balance', 'closing_balance']);

        $net = [];
        foreach ($rows as $row) {
            $delta = (float) $row->closing_balance - (float) $row->opening_balance;
            $amount = (float) $row->amount;
            $total = (float) $row->total_amount;
            $realRefund = ($amount > 0 && abs($delta - $amount) < 0.02)
                || ($total > 0 && abs($delta - $total) < 0.02);
            $orderId = (string) $row->order_id;
            if ((string) $row->transaction_type === 'Refund' && $realRefund) {
                $net[$orderId] = ($net[$orderId] ?? 0) + ($amount > 0 ? $amount : $total);
            } elseif ((string) $row->transaction_type === 'Refund Reverse' && abs($delta + $amount) < 0.02) {
                $net[$orderId] = ($net[$orderId] ?? 0) - $amount;
            }
        }

        return $net;
    }
}
