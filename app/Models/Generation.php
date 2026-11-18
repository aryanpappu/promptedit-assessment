<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Generation extends Model
{
    /** pending: saved by us, not yet accepted by Pixelforge. rejected: Pixelforge never accepted it. */
    public const STATUSES = ['pending', 'queued', 'processing', 'succeeded', 'failed', 'rejected'];

    public const FINAL = ['succeeded', 'failed', 'rejected'];

    /** Higher rank = later in the lifecycle. A generation never moves to a lower rank. */
    private const RANK = ['pending' => 0, 'queued' => 1, 'processing' => 2, 'succeeded' => 3, 'failed' => 3, 'rejected' => 3];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reference_images' => 'array',
            'rates' => 'array',
            'usage' => 'array',
            'estimated_price_nano' => 'integer',
            'max_price_nano' => 'integer',
            'provider_cost_nano' => 'integer',
            'price_nano' => 'integer',
            'image_url_expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'provider_completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }

    public function canMoveTo(string $status): bool
    {
        return ! $this->isFinal() && (self::RANK[$status] ?? -1) > (self::RANK[$this->status] ?? -1);
    }
}
