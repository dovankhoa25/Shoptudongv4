<?php

namespace App\Services;

use App\Enums\Permission;
use App\Models\AccountAutoJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NickPasswordCodes
{
    public const CODES = ['null', 'null1', 'null2', 'null3', 'null4', 'null5'];

    public static function allowed(User $user): bool
    {
        return !$user->isLocked() && ($user->hasRole('super-admin')
            || $user->getPermissionsViaRoles()->contains('name', Permission::NickPasswordCodes->value));
    }

    public static function configured(User $user): array
    {
        return DB::table('nick_password_codes')->where('user_id', $user->id)
            ->orderBy('code')->pluck('code')->all();
    }

    // Keep the fingerprint for comparisons. The encrypted secret is private to the worker.
    public static function fingerprint(int $owner, string $password): string
    {
        return hash_hmac('sha256', "nick-code/v1/$owner\0".$password, app('encrypter')->getKey());
    }

    public static function save(User $user, string $code, string $password): void
    {
        abort_unless(self::allowed($user), 403);
        self::rejectAlias($password);
        DB::transaction(function () use ($user, $code, $password) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            DB::table('nick_password_codes')->upsert([[
                'user_id' => $user->id, 'code' => $code,
                'password_hash' => self::fingerprint($user->id, $password),
                'secret' => app(NroCredentialCipher::class)->encryptString($password),
                'created_at' => now(), 'updated_at' => now(),
            ]], ['user_id', 'code'], ['password_hash', 'secret', 'updated_at']);
        });
    }

    public static function ready(User $user): array
    {
        return DB::table('nick_password_codes')->where('user_id', $user->id)->whereNotNull('secret')
            ->orderBy('code')->pluck('code')->all();
    }

    public static function secret(int $owner, string $code): ?string
    {
        $value = DB::table('nick_password_codes')->where('user_id', $owner)->where('code', $code)->value('secret');
        return $value === null ? null : app(NroCredentialCipher::class)->decryptString($value);
    }

    public static function rejectAlias(string $password): void
    {
        if (in_array($password, self::CODES, true)) {
            throw ValidationException::withMessages(['account_password' => 'Mã mật khẩu chỉ dùng trong Đăng acc tự động, danh mục #1.']);
        }
    }

    public static function isShared(int $owner, string $password): bool
    {
        return DB::table('nick_password_codes')->where('user_id', $owner)
            ->where('password_hash', self::fingerprint($owner, $password))->exists();
    }

    public static function rejectShared(int $owner, string $password): void
    {
        self::rejectAlias($password);
        if (self::isShared($owner, $password)) {
            throw ValidationException::withMessages(['account_password' => 'Mật khẩu dùng chung chưa thể giao cho khách. Hãy dùng mã khi đăng hoặc đặt mật khẩu riêng.']);
        }
    }

    public static function validateCode(User $owner, int $category, string $code, ?string $secret): void
    {
        abort_unless(self::allowed($owner), 403, 'Bạn chưa được cấp quyền sử dụng mã mật khẩu qua vai trò.');
        if ($category !== 1) {
            throw ValidationException::withMessages(['category_id' => 'Mã mật khẩu chỉ dùng cho acc tầm trung (#1).']);
        }
        $hash = DB::table('nick_password_codes')->where('user_id', $owner->id)->where('code', $code)->value('password_hash');
        if (!$hash) {
            throw ValidationException::withMessages(['account_password' => 'Bạn chưa cấu hình mã mật khẩu này.']);
        }
        if ($secret === null || !hash_equals($hash, self::fingerprint($owner->id, $secret))) {
            throw ValidationException::withMessages(['capture_password' => 'Mật khẩu của acc không khớp với mã đã chọn.']);
        }
    }

    public static function checkJob(User $owner, AccountAutoJob $job): void
    {
        if ($job->password_code !== null) {
            self::validateCode($owner, $job->category_id, $job->password_code, $job->account_password);
        }
    }
}
