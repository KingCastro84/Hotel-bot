<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confirms that POST webhook calls really come from Meta by checking the
 * X-Hub-Signature-256 header against the raw body using the App Secret.
 * Disable only for local Postman testing via WHATSAPP_VERIFY_SIGNATURE=false.
 */
class VerifyWhatsAppSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('services.whatsapp.verify_signature')) {
            return $next($request);
        }

        $secret = config('services.whatsapp.app_secret');
        $header = $request->header('X-Hub-Signature-256', '');

        if (empty($secret) || ! str_starts_with($header, 'sha256=')) {
            abort(403, 'Missing signature');
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, $header)) {
            abort(403, 'Invalid signature');
        }

        return $next($request);
    }
}
