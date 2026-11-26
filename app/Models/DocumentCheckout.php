<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Exclusive edit lock on a workbook while it is open for editing in Excel (ADR-054). */
class DocumentCheckout extends Model
{
    use BelongsToFirm;

    protected $fillable = ['document_id', 'user_id', 'base_version_id', 'channel', 'checked_out_at', 'expires_at'];

    protected function casts(): array
    {
        return ['checked_out_at' => 'datetime', 'expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (DocumentCheckout $c) => $c->uuid ??= (string) Str::uuid());
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function baseVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'base_version_id');
    }

    /** Open = not released and not past its expiry. */
    public function scopeOpen(Builder $q): void
    {
        $q->whereNull('released_at')->where('expires_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->released_at === null && $this->expires_at->isFuture();
    }
}
