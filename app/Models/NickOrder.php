<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NickOrder extends Model
{
    protected $hidden = ['handover_password', 'handover_candidate', 'handover_change_id', 'auto_worker_instance'];
    protected $attributes = ['handover_status' => 'ready'];

    protected function casts(): array
    {
        return [
            'handover_password' => \App\Casts\NroCredential::class,
            'handover_candidate' => \App\Casts\NroCredential::class,
            'handover_started_at' => 'datetime', 'auto_polled_at' => 'datetime', 'auto_inventory_at' => 'datetime',
            'recheck_at' => 'datetime', 'reviewed_at' => 'datetime', 'handed_over_at' => 'datetime',
        ];
    }

    public function buyerPassword(Nick $nick): ?string
    {
        if ($this->status !== 'completed' || $this->handover_status !== 'ready') return null;
        if ($nick->requires_handover) return $this->handed_over_at ? $this->handover_password : null;

        return \App\Helpers\AccountEncrypt::decrypt($nick->account_password);
    }

    protected $fillable = [
        'nick_id',
        'buyer_id',
        'seller_id',
        'price',
        'commission',
        'handover_status', 'inventory_review', 'recheck_at', 'auto_handover_phase',
        'status',
    ];

    public function nick()
    {
        return $this->belongsTo(Nick::class);
    }

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }
}
