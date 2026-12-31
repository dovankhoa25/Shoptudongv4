<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class VerifyRecaptcha
{
    public function handle(Request $request, Closure $next): Response
    {
        $validated = $request->validate([
            'captcha' => ['bail', 'required', 'string', 'max:4096'],
        ], [
            'captcha.required' => 'Vui lòng xác minh CAPTCHA trước khi nạp thẻ.',
            'captcha.string' => 'CAPTCHA không hợp lệ.',
            'captcha.max' => 'CAPTCHA không hợp lệ.',
        ]);

        $secret = config('services.recaptcha.secret');
        if (blank($secret)) {
            return $this->unavailable();
        }

        try {
            $response = Http::asForm()->connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => $secret,
                    'response' => $validated['captcha'],
                ]);
        } catch (ConnectionException) {
            return $this->unavailable();
        }

        $success = $response->json('success');
        $errors = (array) $response->json('error-codes', []);
        if (! $response->successful() || ! is_bool($success)
            || array_intersect($errors, ['missing-input-secret', 'invalid-input-secret', 'bad-request'])) {
            return $this->unavailable();
        }

        if (! $success || ! $this->isShopHost($response->json('hostname'))) {
            throw ValidationException::withMessages([
                'captcha' => 'CAPTCHA không hợp lệ hoặc đã hết hạn. Vui lòng xác minh lại.',
            ]);
        }

        return $next($request);
    }

    private function isShopHost(mixed $hostname): bool
    {
        if (! is_string($hostname) || $hostname === '') {
            return false;
        }

        // ApplyFrontendClientCors includes both static and registered first-party shop origins.
        foreach (config('cors.allowed_origins', []) as $origin) {
            if (strcasecmp((string) parse_url($origin, PHP_URL_HOST), $hostname) === 0) {
                return true;
            }
        }

        return false;
    }

    private function unavailable(): Response
    {
        return response()->json([
            'success' => false,
            'message' => 'Tạm thời không thể xác minh CAPTCHA. Vui lòng thử lại sau.',
        ], 503);
    }
}
