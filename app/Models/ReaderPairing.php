<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A pending Excel sign-in (ADR-053). Not tenant-scoped through BelongsToFirm because the row exists
 * before anyone has signed in; it is read and written only inside TenantContext::runAsSystem() by
 * App\Services\Reader\ReaderAuthService (listed in docs/SECURITY.md).
 */
class ReaderPairing extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const CONSUMED = 'consumed';

    protected $fillable = ['code_challenge', 'user_code', 'device_label', 'requested_ip', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'decided_at' => 'datetime', 'consumed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (ReaderPairing $p) {
            $p->uuid ??= (string) Str::uuid();
            $p->status ??= self::PENDING;
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING && ! $this->isExpired();
    }
}
