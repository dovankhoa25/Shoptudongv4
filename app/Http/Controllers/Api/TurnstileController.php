<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;

final class TurnstileController
{
    public function __invoke(): JsonResponse
    {
        $siteKey = trim((string) config('services.turnstile.site_key'));
        $secret = trim((string) config('services.turnstile.secret'));
        $headers = ['Cache-Control' => 'no-store'];

        if ($siteKey === '' || $secret === '' || $siteKey === $secret) {
            return response()->json([
                'error_code' => 'CAPTCHA_UNAVAILABLE',
                'message' => 'Xác minh bảo mật tạm thời không khả dụng.',
            ], 503, $headers);
        }

        return response()->json(['site_key' => $siteKey], 200, $headers);
    }
}
