<?php

use App\Http\Controllers\Api\ApiGemBotController;
use App\Http\Controllers\Api\ApiGemOrderController;
use App\Http\Controllers\Api\ApiOrderController;
use App\Http\Controllers\Api\App\CarotRechargeController as AppCarotRechargeController;
use App\Http\Controllers\Api\Auth\FacebookLoginController;
use App\Http\Controllers\Api\Auth\BrowserSessionController;
use App\Http\Controllers\Api\Auth\GoogleLoginController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\PasswordController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\Auth\RefreshTokenController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\SessionController;
use App\Http\Middleware\UseBrowserAuthCookie;
use App\Http\Controllers\Api\BotController;
use App\Http\Controllers\Api\CardTypeController;
use App\Http\Controllers\Api\CarotRechargeController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\GpmPayWebhookController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\NickController;
use App\Http\Controllers\Api\OAuthClientController;
use App\Http\Controllers\Api\Profile\BalanceTransactionController;
use App\Http\Controllers\Api\Profile\CardHistoryController;
use App\Http\Controllers\Api\Profile\OrderController;
use App\Http\Controllers\Api\Profile\UserController;
use App\Http\Controllers\Api\RechargeController;
use App\Http\Controllers\Api\ServerController;
use App\Http\Controllers\Api\ServiceOrderController;
use App\Http\Controllers\Api\TurnstileController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ChatRealtimeChannelController;
use App\Http\Middleware\EnsureSsoAdmin;
use App\Http\Middleware\LogCardPartnerCallbackAttempt;
use App\Http\Middleware\VerifyTurnstile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
|
| Giữ URL mặc định của backend, nhưng controller đã chuyển từ JWT sang
| Laravel Passport.
|
*/
Route::prefix('auth')->group(function (): void {
    Route::post('/google', GoogleLoginController::class)
        ->middleware('throttle:10,1');
    Route::post('/facebook', FacebookLoginController::class)
        ->middleware('throttle:10,1');

    Route::post('/register', [RegisterController::class, 'store'])
        ->middleware(['throttle:10,1', VerifyTurnstile::class.':register']);
    Route::post('/login', [LoginController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])
        ->middleware('throttle:5,1');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:5,1');
    Route::post('/refresh', RefreshTokenController::class)
        ->middleware('throttle:30,1');

    Route::prefix('browser')->name('api.browser-auth.')->group(function (): void {
        Route::middleware(['throttle:10,1', UseBrowserAuthCookie::class])->group(function (): void {
            Route::post('/login', [LoginController::class, 'store']);
            Route::post('/register', [RegisterController::class, 'store'])
                ->middleware(VerifyTurnstile::class.':register');
            Route::post('/google', GoogleLoginController::class);
            Route::post('/facebook', FacebookLoginController::class);
        });
        Route::middleware(['throttle:30,1', UseBrowserAuthCookie::class])->group(function (): void {
            Route::post('/refresh', [BrowserSessionController::class, 'refresh'])->name('refresh');
            Route::post('/logout', [BrowserSessionController::class, 'logout'])->name('logout');
        });
    });
});

Route::post('/broadcasting/auth', function (Request $request) {
    return Broadcast::auth($request);
})->middleware(['auth:api', 'throttle:realtime-auth']);

Route::middleware('throttle:public-read')->group(function (): void {
    Route::get('/turnstile', TurnstileController::class);
    Route::get('/carot/pricing', [CarotRechargeController::class, 'pricing']);
    Route::get('/card-types', [CardTypeController::class, 'index']);
    Route::get('/game-types-with-categories', [CategoryController::class, 'index']);
    Route::get('/categories/{slug}/nicks', [NickController::class, 'getByCategory']);
    Route::get('/nick/{id}', [NickController::class, 'show']);
    Route::get('/category/{slug}/service', [CategoryController::class, 'servicesBySlug']);
    Route::get('/categories/{categorySlug}/random-boxes/{boxId}', [NickController::class, 'getRandomBoxDetail']);

    /*
     * Route public bổ sung từ Vangtudong mà backend chưa có.
     */
    Route::get('/servers', [ServerController::class, 'index']);
    Route::get('/bots', [BotController::class, 'index']);
    Route::get('/bots/overview', \App\Http\Controllers\Api\BotOverviewController::class);
    Route::get('/gem/servers', [ServerController::class, 'getGem']);
    Route::get('/gem/bots', [ApiGemBotController::class, 'index']);
    Route::get('/server-prices', [HomeController::class, 'getServerPrices'])->name('api.server.prices');
    Route::get('/server-prices/{serverId}', [HomeController::class, 'getServerPriceById'])->name('api.server.price');
});

// Financial IP throttling runs once in ThrottlePublicIngress, before bindings/controllers.
Route::post('/charge/callback', [RechargeController::class, 'callback'])
    ->middleware([
        // TEMP: comment dòng dưới sau khi kiểm tra TSR có gửi callback tới Laravel hay không.
        // LogCardPartnerCallbackAttempt::class,
    ]);
Route::post('/webhook/sepay', [WebhookController::class, 'handle']);
Route::post('/webhook/gpmpay',GpmPayWebhookController::class);

Route::prefix('app')->name('app.')->group(function (): void {
    Route::get('/carot/recharges/pending', [AppCarotRechargeController::class, 'pending'])->name('carot.pending');
    Route::post('/carot/recharges/{id}/success', [AppCarotRechargeController::class, 'markSuccess'])->name('carot.success');
    Route::post('/carot/recharges/{id}/failed', [AppCarotRechargeController::class, 'markFailed'])->name('carot.failed');
});

Route::prefix('chat')
    ->name('api.chat.')
    ->middleware(['auth:api', 'unlocked.user', 'throttle:chat'])
    ->group(function (): void {
        Route::get('/unread-summary', [ChatController::class, 'unreadSummary'])
            ->middleware(CheckToken::using('chat:read'))
            ->name('unread-summary');
        Route::get('/realtime-channel', ChatRealtimeChannelController::class)
            ->middleware(CheckToken::using('chat:read'))
            ->name('realtime-channel.show');
        Route::get('/conversations', [ChatController::class, 'index'])
            ->middleware(CheckToken::using('chat:read'))
            ->name('conversations.index');
        Route::post('/conversations/resolve', [ChatController::class, 'resolve'])
            ->middleware([CheckToken::using(['chat:read', 'chat:write']), 'throttle:chat-resolve'])
            ->name('conversations.resolve');
        Route::get('/contexts', [ChatController::class, 'contexts'])
            ->middleware(CheckToken::using('chat:read'))
            ->name('contexts.index');
        Route::get('/agents', [ChatController::class, 'agents'])
            ->middleware(CheckToken::using(['chat:read', 'chat:manage']))
            ->name('agents.index');
        Route::get('/conversations/{conversation}', [ChatController::class, 'show'])
            ->middleware(CheckToken::using('chat:read'))
            ->name('conversations.show');
        Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages'])
            ->middleware(CheckToken::using('chat:read'))
            ->name('messages.index');
        Route::post('/conversations/{conversation}/messages', [ChatController::class, 'send'])
            ->middleware([CheckToken::using(['chat:read', 'chat:write']), 'throttle:chat-send'])
            ->name('messages.store');
        Route::post('/conversations/{conversation}/tips', [ChatController::class, 'tip'])
            ->middleware([CheckToken::using(['chat:read', 'chat:write']), 'throttle:10,1'])
            ->name('tips.store');
        Route::post('/conversations/{conversation}/messages/{message}/reactions', [ChatController::class, 'toggleReaction'])
            ->middleware(CheckToken::using(['chat:read', 'chat:write']))
            ->name('messages.reactions.toggle');
        Route::patch('/conversations/{conversation}/read', [ChatController::class, 'read'])
            ->middleware(CheckToken::using(['chat:read', 'chat:write']))
            ->name('read');
        Route::patch('/conversations/{conversation}/assign', [ChatController::class, 'assign'])
            ->middleware(CheckToken::using(['chat:read', 'chat:manage']))
            ->name('assign');
        Route::patch('/conversations/{conversation}/status', [ChatController::class, 'updateStatus'])
            ->middleware(CheckToken::using(['chat:read', 'chat:manage']))
            ->name('status');
    });

Route::middleware(['auth:api', 'unlocked.user', 'throttle:authenticated-api'])->group(function (): void {
    Route::get('/auth/user', [UserController::class, 'getUser'])
        ->middleware(CheckToken::using('profile:read'));
    Route::post('/auth/logout', LogoutController::class)->name('api.logout');

    Route::get('/me', [UserController::class, 'me'])
        ->middleware(CheckToken::using('profile:read'));
    Route::get('/me/balance', [UserController::class, 'balance'])
        ->middleware(CheckToken::using('profile:read'));

    Route::post('/purchase', [NickController::class, 'purchase'])->middleware(CheckToken::using('profile:write'));
    Route::get('/user/profile', [UserController::class, 'getUser'])->middleware(CheckToken::using('profile:read'));

    Route::prefix('profile')->name('api.profile.')->group(function (): void {
        Route::get('/', [UserController::class, 'show'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('show');
        Route::patch('/', [UserController::class, 'update'])
            ->middleware([
                CheckToken::using('profile:read'),
                CheckToken::using('profile:write'),
            ])
            ->name('update');
        Route::get('/auth-providers', [UserController::class, 'providers'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('auth-providers');
        Route::get('/devices', [UserController::class, 'devices'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('devices');
        Route::get('/security-logs', [UserController::class, 'securityLogs'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('security-logs');
        Route::get('/login-attempts', [UserController::class, 'loginAttempts'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('login-attempts');
        Route::get('/punishments', [UserController::class, 'punishments'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('punishments');
        Route::get('/nro-accounts', [UserController::class, 'nroAccounts'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('nro-accounts');
        Route::get('/balance-transactions', [BalanceTransactionController::class, 'index'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('balance-transactions');

        // Route trùng giữa hai dự án: ưu tiên OrderController mặc định của backend.
        Route::get('/orders', [OrderController::class, 'index'])->middleware(CheckToken::using('profile:read'))->name('orders');
        Route::get('/history-card', [CardHistoryController::class, 'index'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('history-card');
        Route::get('/balance-history', [UserController::class, 'getUserBalanceHistory'])
            ->middleware(CheckToken::using('profile:read'))
            ->name('balance-history');
        Route::get('/services', [UserController::class, 'getUserServiceHistory'])->middleware(CheckToken::using('profile:read'))->name('services');
        Route::get('/service-orders/stats', [UserController::class, 'getUserServiceStats'])->middleware(CheckToken::using('profile:read'))
            ->name('service-orders.stats');
        Route::put('/services/{id}/cancel', [UserController::class, 'cancelServiceOrder'])->middleware(CheckToken::using('profile:write'))->name('services.cancel');
        Route::get('/random', [UserController::class, 'getUserRandomHistory'])->middleware(CheckToken::using('profile:read'))->name('random');
        Route::get('/random-stats', [UserController::class, 'getUserRandomStats'])->middleware(CheckToken::using('profile:read'))->name('random-stats');
        Route::post('/avatar', [UserController::class, 'updateAvatar'])->middleware(CheckToken::using('profile:write'))->name('avatar.update');
        Route::delete('/avatar', [UserController::class, 'deleteAvatar'])->middleware(CheckToken::using('profile:write'))->name('avatar.delete');

        /*
         * Route profile bổ sung từ Vangtudong mà backend chưa có.
         */
        Route::get('/gems', [ApiGemOrderController::class, 'index'])->middleware(CheckToken::using('profile:read'))->name('gems');
        Route::get('/withdrawal', [UserController::class, 'getWithdrawal'])->middleware(CheckToken::using('profile:read'))->name('withdrawal.index');
        Route::post('/withdrawal', [UserController::class, 'storeWithdrawal'])->middleware(CheckToken::using('profile:write'))->name('withdrawal.store');
    });

    Route::put('/auth/change-password', [PasswordController::class, 'update'])->middleware(CheckToken::using('profile:write'));

    Route::prefix('account')->name('account.')->group(function (): void {
        Route::post('/logout', LogoutController::class)->name('logout');
        Route::put('/password', [PasswordController::class, 'update'])
            ->middleware(CheckToken::using('profile:write'))
            ->name('password.update');
        Route::get('/sessions', [SessionController::class, 'index'])
            ->middleware(CheckToken::using('sessions:read'))
            ->name('sessions.index');
        Route::delete('/sessions/{session}', [SessionController::class, 'destroy'])
            ->middleware(CheckToken::using('sessions:revoke'))
            ->name('sessions.destroy');
    });

    Route::middleware([
        CheckToken::using('balance:deposit'),
        'throttle:balance-deposit',
        VerifyTurnstile::class.':recharge_card',
    ])->group(function (): void {
        Route::post('/recharge/card', [RechargeController::class, 'store']);
        Route::post('/charge', [RechargeController::class, 'store']);
    });

    Route::get('/carot/recharges', [CarotRechargeController::class, 'index'])->middleware(CheckToken::using('profile:read'));
    Route::post('/carot/recharges', [CarotRechargeController::class, 'store'])->middleware(CheckToken::using('profile:write'));
    Route::get('/carot/recharges/statistics', [CarotRechargeController::class, 'statistics'])->middleware(CheckToken::using('profile:read'));
    Route::get('/carot/recharges/{id}', [CarotRechargeController::class, 'show'])->middleware(CheckToken::using('profile:read'));

    Route::post('/service/orders', [ServiceOrderController::class, 'store'])->middleware(CheckToken::using('profile:write'));
    Route::post('/categories/{categorySlug}/random-boxes/{boxId}/buy', [NickController::class, 'buyRandom'])->middleware(CheckToken::using('profile:write'));
    Route::post('/categories/{categorySlug}/random-boxes/{boxId}/buy-nick/{nickId}', [NickController::class, 'buySpecificNick'])->middleware(CheckToken::using('profile:write'));

    /*
     * Route giao dịch bổ sung từ Vangtudong mà backend chưa có.
     */
    Route::get('/gold/orders', [ApiOrderController::class, 'index'])->middleware(CheckToken::using('profile:read'))->name('gold-orders.index');
    Route::post('/imports', [ImportController::class, 'store'])->middleware(CheckToken::using('profile:write'))->name('imports.store');
    Route::post('/orders', [ApiOrderController::class, 'store'])->middleware(CheckToken::using('profile:write'))->name('orders.store');
    Route::get('/gem/orders', [ApiGemOrderController::class, 'index'])->middleware(CheckToken::using('profile:read'))->name('gem-orders.index');
    Route::post('/gem/orders', [ApiGemOrderController::class, 'store'])->middleware(CheckToken::using('profile:write'))->name('gem-orders.store');

    Route::prefix('admin/oauth-clients')
        ->middleware([
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            EnsureSsoAdmin::class,
            CheckToken::using('oauth-clients:manage'),
        ])
        ->name('admin.oauth-clients.')
        ->group(function (): void {
            Route::get('/', [OAuthClientController::class, 'index'])->name('index');
            Route::post('/', [OAuthClientController::class, 'store'])->name('store');
            Route::put('/{clientId}', [OAuthClientController::class, 'update'])->name('update');
            Route::post('/{clientId}/regenerate-secret', [OAuthClientController::class, 'regenerateSecret'])
                ->name('regenerate-secret');
            Route::delete('/{clientId}', [OAuthClientController::class, 'destroy'])->name('destroy');
        });
});
