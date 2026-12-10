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
            'data' => $rows->map(function ($row) {
                $when = $row->created_at ?: $row->transaction_date;

                return [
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
                    'status' => (string) ($row->status ?: '-'),
                    'remark' => (string) ($row->remark ?: '-'),
                ];
            })->values(),
        ]);
    }
}
