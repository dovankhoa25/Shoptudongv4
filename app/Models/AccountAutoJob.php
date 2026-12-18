<?php

namespace App\Models;

use App\Casts\NroCredential;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class AccountAutoJob extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $guarded = [];
    protected $hidden = ['handover_login_password', 'account_password', 'password_code', 'lease_token', 'result_hash', 'active_key', 'capture_key', 'claim_key'];
    public function nick() { return $this->belongsTo(Nick::class); }
    protected function casts(): array
    {
        return ['handover_login_password' => NroCredential::class, 'account_password' => NroCredential::class, 'future_chest' => 'boolean',
            'expected_character_id' => 'integer', 'image_refresh_nick_id' => 'integer', 'lease_until' => 'datetime', 'manifest' => 'array', 'snapshot' => 'array'];
    }
}
