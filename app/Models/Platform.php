<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One connected SaaS platform that serves the standard tenant feed. The token is encrypted at rest and never
 * serialised.
 */
class Platform extends Model
{
    use HasFactory;

    /** Minutes between normal sync passes a person may choose. */
    public const INTERVALS = [5, 15, 30, 60];

    protected $fillable = [
        'user_id', 'name', 'slug', 'base_url', 'token', 'is_active', 'sync_interval_minutes', 'sync_contacts',
        'last_sync_started_at', 'last_synced_at', 'last_full_sync_at', 'last_contacts_synced_at', 'sync_cursor', 'last_error',
        'tenant_count', 'platform_version',
    ];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'is_active' => 'boolean',
            'sync_contacts' => 'boolean',
            'sync_interval_minutes' => 'integer',
            'tenant_count' => 'integer',
            'last_sync_started_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_full_sync_at' => 'datetime',
            'last_contacts_synced_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(PlatformTenant::class);
    }

    /**
     * Whether a normal pass should start now: active, and the chosen interval has passed since the LAST ATTEMPT (not
     * the last success), so a failing platform is retried at its normal pace instead of every minute.
     */
    public function isDue(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return $this->last_sync_started_at === null
            || $this->last_sync_started_at->lte(now()->subMinutes($this->sync_interval_minutes));
    }

    /** @return Collection<int, self> */
    public static function due(): Collection
    {
        return static::query()->where('is_active', true)->get()->filter(fn (self $p): bool => $p->isDue())->values();
    }
}
