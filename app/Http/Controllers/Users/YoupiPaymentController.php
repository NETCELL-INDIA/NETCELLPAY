<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Services\Youpi\YoupiPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class YoupiPaymentController extends Controller
{
    public function __construct(private YoupiPaymentService $payments)
    {
    }

    public function create(Request $request)
    {
        $user = DB::table('users')->where('id', session('user_id'))->first();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.'], 401);
        }

        $result = $this->payments->createForUser($user, $request->input('amount'));

        return response()->json($result['body'], $result['http']);
    }

    public function createApi(Request $request)
    {
        $user = DB::table('users')->where('id', (int) $request->input('user_id'))->first();
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.'], 401);
        }

        $result = $this->payments->createForUser($user, $request->input('amount'));

        return response()->json($result['body'], $result['http']);
    }

    public function appCheckoutApi(Request $request)
    {
        $stopped = \App\Services\SystemSettingService::blockedMessage();
        if ($stopped) {
            return response()->json(['type' => 'error', 'message' => $stopped]);
        }
        if ($request->filled('login_key')) {
            $user = DB::table('users')
                ->where('login_key', $request->input('login_key'))
                ->where('id', $request->input('user_id'))
                ->first();
        } else {
            $user = DB::table('users')->where('id', session('user_id'))->first();
        }
        if (! $user) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.'], 401);
        }

        $checkout = $this->payments->appCheckout($user, $request->input('amount'));

        return response()->json($checkout['body'], $checkout['http']);
    }

    public function status(Request $request)
    {
        $userId = (int) session('user_id');
        if ($userId <= 0) {
            return response()->json(['type' => 'error', 'message' => 'Login details were not found.'], 401);
        }

        $result = $this->payments->syncStatus($userId, trim((string) $request->input('paymentId')));

        return response()->json($result['body'], $result['http']);
    }

    public function statusApi(Request $request)
    {
        $result = $this->payments->syncStatus(
            (int) $request->input('user_id'),
            trim((string) $request->input('paymentId'))
        );

        return response()->json($result['body'], $result['http']);
    }

    public function appOrderStatus(Request $request, string $order_id = '')
    {
        $lookupId = trim((string) ($order_id !== '' ? $order_id : $request->input('order_id')));
        if ($lookupId === '') {
            return response()->json(['type' => 'error', 'message' => 'order id not found.']);
        }
        $status = $this->payments->appOrderStatus($lookupId);
        if ($status === null) {
            return response()->json(['type' => 'error', 'message' => 'record not found.']);
        }

        return response()->json($status);
    }

    /**
     * Signature is checked against the raw body before JSON is decoded.
     */
    public function webhook(Request $request)
    {
        $result = $this->payments->handleWebhook(
            $request->getContent(),
            $request->header('X-Gateway-Signature'),
            $request->header('X-Gateway-Delivery-Id')
        );

        return response()->json($result['body'], $result['http']);
    }
}
