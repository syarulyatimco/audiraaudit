<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Bearer token for the Excel add-in. Only the SHA-256 hash of the secret is stored (ADR-053). */
class ReaderToken extends Model
{
    use BelongsToFirm;

    protected $fillable = ['user_id', 'reader_pairing_id', 'token_hash', 'device_label', 'created_ip', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (ReaderToken $t) => $t->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function scopeUsable(Builder $q): void
    {
        $q->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
