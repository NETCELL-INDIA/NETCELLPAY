<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Services\WalletAlert;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;

class WalletController extends Controller
{
    public function index(Request $request)
    {
        $user = $this->currentUser();
        abort_unless($user, 403);
        WalletAlert::ensure();
        $user = $this->currentUser() ?: $user;

        [$fromDay, $toDay] = $this->range($request);
        $fromDt = $fromDay.' 00:00:00';
        $toDt = $toDay.' 23:59:59';
        $userId = (int) $user->id;

        WalletAlert::recordPortalNotice($user);

        $totals = DB::table('reports')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$fromDt, $toDt])
            ->whereIn('fund_type', ['Credit', 'Debit'])
            ->selectRaw("
                COALESCE(SUM(CASE WHEN fund_type = 'Credit' THEN amount ELSE 0 END), 0) as total_credit,
                COALESCE(SUM(CASE WHEN fund_type = 'Debit' THEN amount ELSE 0 END), 0) as total_debit
            ")
            ->first();

        $movements = DB::table('reports')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$fromDt, $toDt])
            ->whereIn('fund_type', ['Credit', 'Debit'])
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'created_at', 'order_id', 'transaction_type', 'fund_type', 'amount', 'opening_balance', 'closing_balance', 'remark']);

        $balances = report_period_balances($userId, $fromDt, $toDt);

        return view('users.fund.wallet', [
            'user' => $user,
            'fromDay' => $fromDay,
            'toDay' => $toDay,
            'balance' => round((float) $user->wallet_balance, 2),
            'maintain' => round((float) ($user->minium_balance ?? 0), 2),
            'companyAlert' => WalletAlert::company(),
            'personalAlert' => WalletAlert::personal($user),
            'effectiveAlert' => WalletAlert::effective($user),
            'opening' => $balances['opening'],
            'closing' => $balances['closing'],
            'totalCredit' => round((float) ($totals->total_credit ?? 0), 2),
            'totalDebit' => round((float) ($totals->total_debit ?? 0), 2),
            'movements' => $movements,
            'requests' => $this->recentRequests($userId),
            'receipts' => $this->recentReceipts($userId),
            'notices' => $this->recentNotices($userId),
        ]);
    }

    public function saveAlert(Request $request)
    {
        WalletAlert::ensure();
        $user = $this->currentUser();
        if (! $user) {
            abort(403);
        }

        $raw = trim((string) $request->input('wallet_alert_below', ''));
        if ($raw === '' || $raw === '0' || $raw === '0.0' || $raw === '0.00') {
            $value = null;
        } elseif (! preg_match('/^\d{1,8}(\.\d{1,2})?$/', $raw)) {
            Session::flash('error', 'Alert amount must be a number from 0 to 10000000, with up to 2 decimals.');

            return redirect()->route('userWallet')->withInput();
        } else {
            $value = round((float) $raw, 2);
            if ($value <= 0) {
                $value = null;
            } elseif ($value > 10000000) {
                Session::flash('error', 'Alert amount must be a number from 0 to 10000000, with up to 2 decimals.');

                return redirect()->route('userWallet')->withInput();
            }
        }

        if (! Schema::hasColumn('users', 'wallet_alert_below')) {
            Session::flash('error', 'Alert was not saved. Please try again.');

            return redirect()->route('userWallet');
        }

        DB::table('users')->where('id', $user->id)->where('login_key', Session::get('login_key'))->update([
            'wallet_alert_below' => $value,
            'updated_at' => now(),
        ]);
        Session::flash('success', $value === null
            ? 'Personal alert cleared. The company alert is still active.'
            : 'Personal low-balance alert saved. Wallet balance was not changed.');

        return redirect()->route('userWallet');
    }

    private function currentUser(): ?object
    {
        $columns = ['id', 'wallet_balance', 'minium_balance', 'role_id', 'login_key'];
        if (Schema::hasColumn('users', 'wallet_alert_below')) {
            $columns[] = 'wallet_alert_below';
        }

        return DB::table('users')
            ->where('id', Session::get('user_id'))
            ->where('login_key', Session::get('login_key'))
            ->whereNotIn('role_id', [1, 2])
            ->first($columns);
    }

    private function range(Request $request): array
    {
        $today = Carbon::today()->format('Y-m-d');
        $from = (string) $request->query('from_date', $today);
        $to = (string) $request->query('to_date', $from);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = $today;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $from;
        }
        if ($to < $from) {
            $to = $from;
        }

        return [$from, $to];
    }

    private function recentRequests(int $userId)
    {
        try {
            if (! Schema::hasTable('fund_requests')) {
                return collect();
            }

            $wanted = ['order_id', 'amount', 'status', 'transfer_mode', 'created_at'];
            $have = array_flip(Schema::getColumnListing('fund_requests'));
            $select = array_values(array_filter($wanted, function ($column) use ($have) {
                return isset($have[$column]);
            }));
            if ($select === []) {
                return collect();
            }

            return DB::table('fund_requests')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(10)
                ->get($select);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    private function recentReceipts(int $userId)
    {
        try {
            if (! Schema::hasTable('payment_receipts')) {
                return collect();
            }

            return DB::table('payment_receipts')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'receipt_number', 'amount', 'created_at']);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    private function recentNotices(int $userId)
    {
        try {
            if (! Schema::hasTable('wallet_notices')) {
                return collect();
            }

            return DB::table('wallet_notices')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(15)
                ->get(['notice_date', 'message', 'created_at']);
        } catch (\Throwable $e) {
            return collect();
        }
    }
}
