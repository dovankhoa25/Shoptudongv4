<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServerGameLogin extends Model
{
    use HasFactory;
    protected $table = 'server_game_login';
    // The legacy table has explicit integer IDs, not an auto-increment primary key.
    public $incrementing = false;
    protected $fillable = ['ip', 'port', 'name', 'server_id'];
    protected $casts = ['server_id' => 'integer'];
    public function displayServer(): BelongsTo { return $this->belongsTo(Server::class, 'server_id'); }
    public function hasLoginEndpoint(): bool
    {
        return (bool) preg_match('/^[a-z0-9.:-]+$/iD', (string) $this->ip)
            && ctype_digit((string) $this->port) && (int) $this->port >= 1 && (int) $this->port <= 65535;
    }
    public function canAutoPublish(): bool { return $this->hasLoginEndpoint() && (bool) $this->displayServer?->status; }
}
