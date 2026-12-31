<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class VerifyTurnstile
{
    private const EXPIRED = 'CAPTCHA đã hết hạn hoặc đã được dùng. Vui lòng xác minh lại.';

    public function handle(Request $request, Closure $next, string $action): Response
    {
        $token = $request->validate([
            'captcha' => ['bail', 'required', 'string', 'max:2048'],
        ], [
            'captcha.required' => 'Vui lòng hoàn tất xác minh bảo mật.',
            'captcha.string' => 'CAPTCHA không hợp lệ.',
            'captcha.max' => 'CAPTCHA không hợp lệ.',
        ])['captcha'];

        $siteKey = trim((string) config('services.turnstile.site_key'));
        $secret = trim((string) config('services.turnstile.secret'));
        if ($siteKey === '' || $secret === '' || $siteKey === $secret) {
            return $this->unavailable('configuration');
        }

        $usedKey = 'turnstile:used:'.hash('sha256', $token);
        if (Cache::has($usedKey)) {
            throw ValidationException::withMessages(['captcha' => self::EXPIRED]);
        }

        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                ]);
        } catch (ConnectionException) {
            return $this->unavailable('connection');
        }

        $success = $response->json('success');
        $errors = $response->json('error-codes', []);
        if (! $response->successful() || ! is_bool($success) || ! is_array($errors)) {
            return $this->unavailable('invalid_response');
        }
        if (! $success || $errors !== []) {
            if (in_array('timeout-or-duplicate', $errors, true)) {
                throw ValidationException::withMessages(['captcha' => self::EXPIRED]);
            }
            if (in_array('invalid-input-response', $errors, true) || in_array('missing-input-response', $errors, true)) {
                throw ValidationException::withMessages(['captcha' => 'CAPTCHA không hợp lệ. Vui lòng xác minh lại.']);
            }

            return $this->unavailable('verification');
        }

        if ($response->json('action') !== $action) {
            throw ValidationException::withMessages(['captcha' => 'CAPTCHA không hợp lệ cho thao tác này. Vui lòng xác minh lại.']);
        }
        if (! $this->isShopHost($request, $response->json('hostname'))) {
            throw ValidationException::withMessages(['captcha' => 'CAPTCHA không khớp tên miền của shop. Vui lòng liên hệ hỗ trợ.']);
        }

        // Closely spaced requests can both pass Siteverify before redemption propagates.
        if (! Cache::add($usedKey, true, 300)) {
            throw ValidationException::withMessages(['captcha' => self::EXPIRED]);
        }

        return $next($request);
    }

    private function isShopHost(Request $request, mixed $hostname): bool
    {
        if (! is_string($hostname) || $hostname === '') {
            return false;
        }
        $origin = $request->header('Origin');
        if ($origin !== null && strcasecmp((string) parse_url($origin, PHP_URL_HOST), $hostname) !== 0) {
            return false;
        }

        // ApplyFrontendClientCors includes static origins and active first-party shops.
        foreach (config('cors.allowed_origins', []) as $allowed) {
            if (strcasecmp((string) parse_url($allowed, PHP_URL_HOST), $hostname) === 0) {
                return true;
            }
        }

        return false;
    }

    private function unavailable(string $reason): Response
    {
        RateLimiter::attempt('turnstile:log:'.$reason, 1, static function () use ($reason): void {
            Log::warning('Turnstile unavailable', ['reason' => $reason]);
        });

        return response()->json([
            'success' => false,
            'error_code' => 'CAPTCHA_UNAVAILABLE',
            'message' => 'Hệ thống xác minh bảo mật đang gặp sự cố. Vui lòng thử lại sau.',
        ], 503);
    }
}
