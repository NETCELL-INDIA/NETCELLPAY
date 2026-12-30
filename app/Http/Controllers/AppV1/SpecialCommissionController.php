<?php

namespace App\Http\Controllers\AppV1;

use App\Http\Controllers\Controller;
use App\Services\SpecialCommissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SpecialCommissionController extends Controller
{
    public function index(Request $post)
    {
        $validator = \Validator::make($post->all(), ['provider_id' => 'required|integer|min:1']);
        if ($validator->fails()) {
            return response()->json(['type' => 'error', 'message' => $validator->errors()->first()]);
        }

        $providerId = (int) $post->provider_id;
        $provider = DB::table('providers')->where('id', $providerId)->first();
        $map = $provider ? SpecialCommissionService::forRequest($post, [$provider]) : [];

        return response()->json([
            'type' => 'success',
            'message' => 'Special commissions loaded.',
            'provider_id' => $providerId,
            'special_commissions' => $map[$providerId] ?? [],
        ]);
    }
}
