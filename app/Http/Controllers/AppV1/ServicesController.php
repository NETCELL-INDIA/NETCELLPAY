<?php

namespace App\Http\Controllers\AppV1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Users\BillPaymentsController;
use App\Http\Controllers\Users\RechargeController;
use App\Services\BbpsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServicesController extends Controller
{
    public function servicesList(Request $post)
    {
        $services = BbpsService::servicesWithProviders();

        return response()->json([
            'type' => 'success',
            'message' => 'Services loaded.',
            'recharge_services' => $services['recharge'],
            'bbps_services' => $services['bbps'],
            'mobile_provider' => \helpers::providersForApp(1),
            'dth_provider' => \helpers::providersForApp(2),
            'postpaid_provider' => \helpers::providersForApp([4, 15]),
        ]);
    }

    public function serviceProviders(Request $post)
    {
        $validator = \Validator::make($post->all(), ['service_id' => 'required|numeric']);
        if ($validator->fails()) {
            return response()->json(['type' => 'error', 'message' => $validator->errors()->first()]);
        }

        // AppUserCheck puts the authenticated user on the request. Copy it into
        // session when a session exists so user_down matches that retailer.
        if ($post->filled('user_id')) {
            try {
                \Session::put('user_id', (int) $post->user_id);
            } catch (\Throwable $e) {
                // API routes may not start a session. user_down then uses request user_id.
            }
        }

        // Hide soft-deleted rows such as old Airtel id 5. Keep status 0 so OFF operators still show.
        // NULL deleted_at stays visible, same as home mobile_provider / dth_provider.
        $providerRows = \helpers::providersForApp((int) $post->service_id)->values();
        $specialCommissions = \App\Services\SpecialCommissionService::forRequest($post, $providerRows);

        $providers = $providerRows
            ->map(function ($row) use ($specialCommissions) {
                return (object) [
                    'id' => $row->id,
                    'provider_name' => $row->provider_name,
                    'provider_logo' => $row->provider_logo ?? null,
                    'service_id' => $row->service_id,
                    'plan_sheet_image_url' => $row->plan_sheet_image_url ?? '',
                    'special_commissions' => $specialCommissions[(int) $row->id] ?? [],
                    'status' => (int) ($row->status ?? 0),
                    'provider_down' => (int) ($row->provider_down ?? 0),
                    'user_down' => (int) ($row->user_down ?? 0),
                ];
            });

        return response()->json([
            'type' => 'success',
            'message' => 'Providers loaded.',
            'data' => $providers,
        ]);
    }

    public function billParams(Request $post)
    {
        // App sends login_key/user_id (no web session). Align with website controller.
        if ($post->filled('user_id')) {
            \Session::put('user_id', (int) $post->user_id);
        }
        if (!$post->filled('id') && $post->filled('provider_id')) {
            $post->merge(['id' => $post->provider_id]);
        }

        return app(BillPaymentsController::class)->fetchProviderParams($post);
    }

    public function billFetch(Request $post)
    {
        if ($post->filled('user_id')) {
            \Session::put('user_id', (int) $post->user_id);
        }

        return app(BillPaymentsController::class)->fetchBill($post);
    }

    public function billPay(Request $post)
    {
        if ($post->filled('user_id')) {
            \Session::put('user_id', (int) $post->user_id);
        }
        $post->merge([
            'transaction_type' => 'Bill Pay',
        ]);

        return app(RechargeController::class)->rechargeCall($post);
    }
}
