<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Developmental feedback on a working paper (ADR-056). Visible to the engagement team, kept in the
 * audit file, never blocks sign-off and is not part of the signed content hash. Written once: the
 * database refuses edits and deletes; only the coachee's "read" acknowledgement can be recorded.
 */
class CoachingNote extends Model
{
    use BelongsToFirm;

    protected $fillable = ['working_paper_id', 'author_id', 'coachee_id', 'body'];

    protected function casts(): array
    {
        return ['acknowledged_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (CoachingNote $n) => $n->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function workingPaper(): BelongsTo
    {
        return $this->belongsTo(WorkingPaper::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function coachee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coachee_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
