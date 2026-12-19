<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Mahasiswa;
use App\Models\Membership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class MembershipController extends Controller
{
    public function mahasiswaIndex(): JsonResponse
    {
        return response()->json(
            Mahasiswa::with('memberships.plan')->orderBy('id')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mahasiswa_id' => ['required', 'exists:mahasiswas,id'],
            'membership_plan_id' => ['required', 'exists:membership_plans,id'],
        ]);

        $membership = Membership::create([
            ...$validated,
            'status' => 'pending',
        ]);

        return response()->json($membership->load(['mahasiswa', 'plan']), 201);
    }

    public function show(Membership $membership): JsonResponse
    {
        return response()->json($membership->load(['mahasiswa', 'plan']));
    }

    public function createSnapTransaction(Membership $membership): JsonResponse
    {
        $membership->load(['mahasiswa', 'plan']);

        if ($membership->status === 'active') {
            return response()->json([
                'message' => 'Membership is already active',
            ], 409);
        }

        $serverKey = (string) config('services.midtrans.server_key');
        if ($serverKey === '') {
            return response()->json([
                'message' => 'Midtrans server key is not configured',
            ], 500);
        }

        $orderId = 'MEM-'.$membership->id.'-'.now()->timestamp;
        $grossAmount = (int) $membership->plan->harga;

        $membership->update([
            'order_id' => $orderId,
            'status' => 'pending',
        ]);

        $isProduction = (bool) config('services.midtrans.is_production', false);
        $snapUrl = $isProduction
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

        $payload = [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ],
            'customer_details' => [
                'first_name' => $membership->mahasiswa->nama,
            ],
        ];

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->post($snapUrl, $payload);

        if ($response->failed()) {
            return response()->json([
                'message' => 'Failed to create Midtrans Snap transaction',
                'status' => $response->status(),
                'error' => $response->json('error_messages') ?? $response->body(),
            ], 502);
        }

        $data = $response->json();

        $membership->update([
            'snap_token' => $data['token'] ?? null,
            'redirect_url' => $data['redirect_url'] ?? null,
        ]);

        return response()->json([
            'order_id' => $orderId,
            'gross_amount' => $grossAmount,
            'snap_token' => $membership->snap_token,
            'redirect_url' => $membership->redirect_url,
            'membership' => $membership->fresh(['mahasiswa', 'plan']),
        ]);
    }
}
