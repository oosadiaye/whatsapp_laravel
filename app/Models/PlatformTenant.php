<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The local mirror of one tenant on a connected platform (one row per platform + tenant id). */
class PlatformTenant extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_TRIAL = 'trial';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_PENDING = 'pending';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUSES = [
        self::STATUS_ACTIVE, self::STATUS_TRIAL, self::STATUS_SUSPENDED, self::STATUS_CANCELLED, self::STATUS_PENDING,
    ];

    protected $fillable = [
        'platform_id', 'external_id', 'name', 'slug', 'domain', 'url', 'status', 'plan',
        'owner_name', 'owner_email', 'owner_phone', 'remote_created_at', 'trial_ends_at', 'last_active_at',
        'users_count', 'extra', 'synced_at', 'removed_remote_at', 'contact_id',
    ];

    protected function casts(): array
    {
        return [
            'extra' => 'array',
            'users_count' => 'integer',
            'remote_created_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'last_active_at' => 'datetime',
            'synced_at' => 'datetime',
            'removed_remote_at' => 'datetime',
        ];
    }

    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** Tenants the platform still returns (not marked removed by a full pass). */
    public function scopeStillThere(Builder $query): Builder
    {
        return $query->whereNull('removed_remote_at');
    }

    public function isRemoved(): bool
    {
        return $this->removed_remote_at !== null;
    }

    public function hasOwnerContact(): bool
    {
        return filled($this->owner_phone) || filled($this->owner_email);
    }

    /** The status as it should drive group membership: a tenant gone from its platform counts as cancelled. */
    public function effectiveStatus(): string
    {
        return $this->isRemoved() ? self::STATUS_CANCELLED : $this->status;
    }
}
