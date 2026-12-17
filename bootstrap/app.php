<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [__DIR__.'/../routes/web.php', __DIR__.'/../routes/nro-shop-admin.php'],
        api: [__DIR__.'/../routes/api.php', __DIR__.'/../routes/nro-shop.php'],
        channels: __DIR__.'/../routes/channels.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')->prefix('app/v3')->group(base_path('routes/app_v3.php'));
            Route::middleware('api')
                ->prefix('app')
                ->group(base_path('routes/app.php'));

            Route::middleware('webhooks')
                ->prefix('webhooks')
                ->name('webhooks.')
                ->group(base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Game passwords are opaque values; match Laravel's existing password exceptions.
        $middleware->trimStrings(except: ['account_password', 'account_password_confirmation', 'capture_password',
            fn (Request $request) => $request->is('admin/games/accounts/auto/bulk', 'admin/games/accounts/auto/bulk/preview')]);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class,
            \App\Http\Middleware\ResolveSecurityClientIp::class);
        $middleware->prepend(\App\Http\Middleware\ApplyFrontendClientCors::class);
        $middleware->prepend(\App\Http\Middleware\StartTrafficTiming::class);
        // Must run before CORS origins, security caches and route throttling use DB/Redis.
        $middleware->prepend(\App\Http\Middleware\RestrictFinancialWebhookIngress::class);
        $middleware->append(\App\Http\Middleware\ThrottlePublicIngress::class);

        $middleware->web(append: [
            \App\Http\Middleware\EnforceIpBlock::class,
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \App\Http\Middleware\RequireApprovedAdminDevice::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            // Keep the Link header small on full page loads. Vite still emits all preload tags in HTML.
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::using(5),
        ]);
        $middleware->api(prepend: [\App\Http\Middleware\EnforceIpBlock::class]);
        $middleware->alias([
            'auth' => \App\Http\Middleware\Authenticate::class,
            'permission' => \App\Http\Middleware\RequirePermission::class,
            'https.required' => \App\Http\Middleware\RequireHttps::class,
            'app' => \App\Http\Middleware\CheckApiAppKey::class,
            'unlocked.user' => \App\Http\Middleware\EnsureUnlockedUser::class,
            // 'auth.broadcast' => \App\Http\Middleware\AuthenticateBroadcasting::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['account_password', 'account_password_confirmation', 'capture_password', 'text']);
        $exceptions->shouldRenderJsonWhen(function (Request $request, \Throwable $exception): bool {
            return $request->is('api/*', 'app/*') || $request->expectsJson();
        });

        // $exceptions->render(function (AuthenticationException $e, $request) {
        //     return response()->json([
        //         'message' => 'Unauthenticated.'
        //     ], 401);
        // });
        $exceptions->render(function (AuthenticationException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*', 'app/*')) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            // Trường hợp web (FE hoặc Admin)
            return redirect()->guest(route('login'));
        });
    })->create();
