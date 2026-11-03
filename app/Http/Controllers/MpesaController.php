<?php

namespace App\Http\Controllers;

use App\Services\MpesaPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class MpesaController extends Controller
{
    /**
     * Safaricom posts the outcome of a payment request here. The secret in the address is the only
     * authentication Safaricom offers, so a wrong or missing token looks like a page that does not exist.
     */
    public function callback(Request $request, string $token, MpesaPayments $payments): JsonResponse
    {
        $expected = (string) config('mpesa.callback_token');

        if ($expected === '' || ! hash_equals($expected, $token)) {
            abort(404);
        }

        try {
            $payments->handleCallback($request->all());
        } catch (Throwable $e) {
            // Safaricom does not retry; the status check will pick the payment up again.
            Log::error('M-Pesa callback could not be applied: ' . $e->getMessage());
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
