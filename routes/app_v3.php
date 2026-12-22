<?php
use App\Http\Controllers\AppAuto\VersionThree\GemController;
use App\Http\Controllers\AppAuto\VersionThree\GoldController;
use App\Http\Controllers\AppAuto\VersionThree\HeartbeatController;
use App\Http\Controllers\AppAuto\VersionThree\ActivityController;
use App\Http\Middleware\VersionThree\TradingHmac;
use Illuminate\Support\Facades\Route;
Route::middleware([TradingHmac::class, 'throttle:3000,1,trading-v3:'])->group(function (): void {
    Route::post('tool/activate',[\App\Http\Controllers\AppAuto\VersionThree\UnifiedToolController::class,'activate']);
    Route::prefix('nick-handover')->group(function (): void {
        $controller = \App\Http\Controllers\AppAuto\VersionThree\NickHandoverController::class;
        Route::post('sync', [$controller, 'sync']);
        Route::post('orders/{id}/inventory', [$controller, 'inventory'])->whereNumber('id');
        Route::post('orders/{id}/start', [$controller, 'start'])->whereNumber('id');
        Route::post('orders/{id}/complete', [$controller, 'complete'])->whereNumber('id');
    });
    Route::prefix('account-auto')->group(function (): void {
        Route::post('sync', [\App\Http\Controllers\AppAuto\VersionThree\AccountAutoSyncController::class, 'sync']);
        Route::post('jobs/{id}/resume-upload', [\App\Http\Controllers\AppAuto\VersionThree\AccountAutoSyncController::class, 'resumeUpload'])->whereNumber('id');
        $controller = \App\Http\Controllers\AppAuto\VersionThree\AccountAutoController::class;
        Route::post('claim', [$controller, 'claim']);
        Route::post('jobs/{id}/heartbeat', [$controller, 'heartbeat'])->whereNumber('id');
        Route::post('jobs/{id}/images', [$controller, 'image'])->whereNumber('id');
        Route::post('jobs/{id}/images/batch', [$controller, 'imageBatch'])->whereNumber('id');
        Route::post('jobs/{id}/complete', [$controller, 'complete'])->whereNumber('id');
        Route::get('jobs/{id}/receipt', [$controller, 'receipt'])->whereNumber('id');
    });
    Route::prefix('carot/recharges')->group(function (): void {
        $controller=\App\Http\Controllers\Api\App\CarotRechargeController::class;
        Route::get('pending',[$controller,'pending']);
        Route::post('success-batch',[$controller,'markSuccessBatch']);
        Route::get('{id}/attempt',[\App\Http\Controllers\AppAuto\VersionThree\CarotAttemptController::class,'show'])->whereNumber('id');
        Route::post('{id}/attempt',[\App\Http\Controllers\AppAuto\VersionThree\CarotAttemptController::class,'store'])->whereNumber('id');
        Route::post('{id}/success',[$controller,'markSuccess'])->whereNumber('id');
        Route::post('{id}/failed',[$controller,'markFailed'])->whereNumber('id');
    });
    Route::get('config', [GemController::class,'config']);
    Route::post('heartbeat', HeartbeatController::class);
    Route::post('activities', [ActivityController::class, 'batch']);
    Route::get('servers/login', [GemController::class,'servers']);
    Route::get('gem/bots', [GemController::class,'bots']);
    Route::put('gem/bots/{bot}', [GemController::class,'updateBot'])->whereNumber('bot');
    Route::post('gem/bots/{bot}/activity', [GemController::class,'activity'])->whereNumber('bot');
    Route::get('gem-transactions', [GemController::class,'orders']);
    Route::get('gem-transactions/{order}', [GemController::class,'order'])->whereNumber('order');
    Route::put('gem-transactions/{order}', [GemController::class,'updateOrder'])->whereNumber('order');
    Route::get('gold/bots', [GoldController::class,'bots']);
    Route::put('gold/bots/{bot}', [GoldController::class,'updateBot'])->whereNumber('bot');
    Route::post('gold/bots/{bot}/activity', [GoldController::class,'activity'])->whereNumber('bot');
    Route::get('gold-transactions', [GoldController::class,'orders']);
    Route::get('gold-transactions/{order}', [GoldController::class,'order'])->whereNumber('order');
    Route::put('gold-transactions/{order}', [GoldController::class,'updateOrder'])->whereNumber('order');
    Route::get('gold-transfers', [GoldController::class,'transfers']);
    Route::get('gold-transfers/{transfer}', [GoldController::class,'transfer'])->whereUuid('transfer');
    Route::put('gold-transfers/{transfer}', [GoldController::class,'updateTransfer'])->whereUuid('transfer');
});

