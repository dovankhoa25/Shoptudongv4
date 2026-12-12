<?php

namespace App\Http\Middleware;

use App\Services\FirstPartyClientService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

class UseBrowserAuthCookie
{
    public function __construct(private readonly FirstPartyClientService $clients) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Require an exact registered Origin and a JSON request, including for logout.
        if (! $request->isJson()) {
            return response()->json(['message' => 'A JSON request is required.'], 415);
        }

        $validated = $request->validate(['client_id' => ['required', 'uuid']]);
        $client = $this->clients->validate($request, $validated['client_id']);
        $origin = rtrim($request->headers->get('Origin'), '/');
        $cookieName = 'webgame_rt_'.substr(hash('sha256', $client->getKey().':'.$origin), 0, 24);
        // Cloudflare can terminate HTTPS before Laravel sees the request. Only allow
        // an insecure cookie for local HTTP development.
        $localHttp = app()->environment('local', 'testing') && ! $request->isSecure()
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        $cookiePath = '/api/auth/browser';
        $isLogout = $request->routeIs('api.browser-auth.logout');
        $isRefresh = $request->routeIs('api.browser-auth.refresh');

        if ($isLogout || $isRefresh) {
            $request->attributes->set('browser_refresh_token', $request->cookies->get($cookieName));
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        if (! $response->isSuccessful() || ! $response instanceof JsonResponse) {
            return $response;
        }

        $token = null;
        if (! $isLogout) {
            $data = $response->getData(true);
            if ($isRefresh) {
                $token = $data['refresh_token'] ?? null;
                unset($data['refresh_token']);
            } else {
                $token = $data['authorization']['refresh_token'] ?? null;
                unset($data['authorization']['refresh_token']);
            }
            if (! is_string($token) || $token === '') {
                return response()->json(
                    ['message' => 'Máy chủ xác thực không trả về phiên đăng nhập hợp lệ.'],
                    502,
                    ['Cache-Control' => 'no-store, private'],
                );
            }
            $response->setData($data);
        }

        $response->headers->setCookie(Cookie::create(
            name: $cookieName,
            value: $token,
            expire: $isLogout ? 1 : now()->add(Passport::refreshTokensExpireIn()),
            path: $cookiePath,
            secure: ! $localHttp,
            sameSite: $localHttp ? Cookie::SAMESITE_LAX : Cookie::SAMESITE_NONE,
            partitioned: ! $localHttp,
        ));

        return $response;
    }
}
