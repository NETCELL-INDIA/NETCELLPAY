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
