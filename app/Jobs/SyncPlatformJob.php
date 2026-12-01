<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Platform;
use App\Services\Tenants\PlatformFeedException;
use App\Services\Tenants\TenantSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * One platform's tenant sync, run on the queue so a slow platform neither ties up a web request nor delays every other
 * platform behind it. The sync records its own failures on the platform (shown on the Platforms screen); this job only
 * has to make sure nothing escapes as a crash.
 */
class SyncPlatformJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Must stay below TenantSyncService::LOCK_SECONDS so the pass lock outlives the job. */
    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public readonly int $platformId,
        public readonly bool $full = false,
        public readonly bool $acceptRemovals = false,
    ) {}

    public function handle(TenantSyncService $sync): void
    {
        $platform = Platform::query()->where('is_active', true)->find($this->platformId);
        if ($platform === null) {
            return;
        }

        try {
            $sync->sync($platform, $this->full, $this->acceptRemovals);
        } catch (PlatformFeedException) {
            // Already stored in plain language on the platform by the service; nothing more to do.
        }
    }

    public function failed(\Throwable $e): void
    {
        // A timeout or crash: leave a visible trace instead of a silent stop.
        Platform::query()->whereKey($this->platformId)->update([
            'last_error' => Str::limit('The sync stopped unexpectedly ('.class_basename($e).'). It will be tried again.', 300, ''),
        ]);
        report($e);
    }
}
