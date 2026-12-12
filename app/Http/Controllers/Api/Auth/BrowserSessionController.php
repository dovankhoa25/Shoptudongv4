<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FirstPartyTokenService;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

class BrowserSessionController extends Controller
{
    public function __construct(
        private readonly FirstPartyTokenService $tokens,
        private readonly Encrypter $encrypter,
    ) {}

    public function refresh(Request $request): JsonResponse
    {
        $token = $request->attributes->get('browser_refresh_token');
        $claims = $this->refreshClaims($token);
        if (! $claims) {
            return response()->json(['message' => 'Phiên đăng nhập không còn hợp lệ.'], 401);
        }

        return DB::transaction(function () use ($claims, $token): JsonResponse {
            $user = User::query()->lockForUpdate()->find($claims['user_id']);
            if (! $user || $user->isLocked()) {
                return response()->json(['message' => 'Phiên đăng nhập không còn hợp lệ.'], 401);
            }

            return response()->json($this->tokens->refresh($token));
        });
    }

    public function logout(Request $request, LogoutController $logout): JsonResponse
    {
        $token = $request->attributes->get('browser_refresh_token');
        $claims = $this->refreshClaims($token);

        return DB::transaction(function () use ($request, $logout, $claims): JsonResponse {
            if ($claims) {
                $user = User::query()->lockForUpdate()->find($claims['user_id']);
                $refreshToken = Passport::refreshToken()->newQuery()
                    ->with('accessToken')->find($claims['refresh_token_id']);
                if ($user && $refreshToken && ! $refreshToken->revoked
                    && $refreshToken->accessToken && ! $refreshToken->accessToken->revoked
                    && (string) $refreshToken->accessToken->user_id === (string) $user->getKey()) {
                    return $logout->logoutUser($request, $user);
                }
            }

            // Also revoke a still-valid bearer from a session issued before the cutover.
            $user = $request->bearerToken() ? $request->user('api') : null;

            return $user instanceof User
                ? $logout->logoutUser($request, $user)
                : response()->json(['success' => true]);
        });
    }

    private function refreshClaims(?string $token): ?array
    {
        if (! $token || strlen($token) > 4096) {
            return null;
        }

        try {
            $json = Crypto::decryptWithPassword($token, Passport::tokenEncryptionKey($this->encrypter));
        } catch (WrongKeyOrModifiedCiphertextException) {
            return null;
        }

        $claims = json_decode($json, true);
        if (! is_array($claims) || ($claims['client_id'] ?? null) !== config('sso.password_client_id')
            || ! isset($claims['user_id'], $claims['refresh_token_id'], $claims['expire_time'])
            || $claims['expire_time'] < time()) {
            return null;
        }

        return $claims;
    }
}
