<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CarotToolAttempt extends Model
{
    protected $table = 'carot_tool_attempts';
    protected $primaryKey = 'order_id';
    public $incrementing = false;
    protected $guarded = [];
    protected $hidden = ['provider_key', 'journal'];
    protected $casts = ['journal' => 'array'];
}
