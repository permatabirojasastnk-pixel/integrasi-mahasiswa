<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $orderId = (string) $request->input('order_id', '');
        $statusCode = (string) $request->input('status_code', '');
        $grossAmount = (string) $request->input('gross_amount', '');
        $signatureKey = $request->input('signature_key');

        $expectedSignature = hash(
            'sha512',
            $orderId.$statusCode.$grossAmount.(string) config('services.midtrans.server_key')
        );

        if (! is_string($signatureKey) || ! hash_equals($expectedSignature, $signatureKey)) {
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $membership = Membership::with(['mahasiswa', 'plan'])
            ->where('order_id', $orderId)
            ->first();

        if (! $membership) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        $transactionStatus = (string) $request->input('transaction_status', '');
        $fraudStatus = (string) $request->input('fraud_status', 'accept');

        $isPaid = $transactionStatus === 'settlement'
            || ($transactionStatus === 'capture' && in_array($fraudStatus, ['', 'accept'], true));

        if ($isPaid) {
            if ($membership->status === 'active') {
                return response()->json([
                    'message' => 'Notification already processed',
                    'idempotent' => true,
                    'membership' => $membership,
                ]);
            }

            $days = $membership->plan->durasi_hari;

            $membership->update([
                'status' => 'active',
                'start_date' => now()->toDateString(),
                'end_date' => now()->addDays($days)->toDateString(),
            ]);

            return response()->json([
                'message' => 'Notification processed',
                'idempotent' => false,
                'membership' => $membership->fresh(['mahasiswa', 'plan']),
            ]);
        }

        if (in_array($transactionStatus, ['expire', 'cancel', 'deny'], true) && $membership->status !== 'active') {
            $membership->update([
                'status' => 'expired',
            ]);
        }

        return response()->json([
            'message' => 'Notification processed',
            'idempotent' => false,
            'membership' => $membership->fresh(['mahasiswa', 'plan']),
        ]);
    }
}
