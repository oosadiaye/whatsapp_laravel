<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SyncPlatformJob;
use App\Models\Platform;
use App\Services\Tenants\PlatformFeedException;
use App\Services\Tenants\TenantSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Pulls connected platforms' tenant feeds. Ticks every minute and starts only the platforms that are due by their own
 * interval, each as its own queued job (a slow platform must not hold up the rest); `--now` runs them here instead and
 * prints the outcome. `--full` forces a complete pass (the nightly job, which also notices deleted tenants).
 */
class SyncPlatforms extends Command
{
    protected $signature = 'platforms:sync
        {--full : Fetch everything and mark tenants that are gone}
        {--platform= : Only this platform id}
        {--now : Run here and print the result, instead of queuing a job per platform}
        {--accept-removals : Confirm a large removal that a full pass would otherwise refuse}';

    protected $description = 'Sync tenant lists from connected SaaS platforms';

    public function handle(TenantSyncService $sync): int
    {
        $full = (bool) $this->option('full');
        $accept = (bool) $this->option('accept-removals');
        $now = (bool) $this->option('now');

        $platforms = match (true) {
            filled($this->option('platform')) => Platform::query()->where('is_active', true)->whereKey((int) $this->option('platform'))->get(),
            $full => Platform::query()->where('is_active', true)->get(),
            default => Platform::due(),
        };

        $failed = 0;
        foreach ($platforms as $platform) {
            if (! $now) {
                // Stamp the attempt first so the next minute's tick does not queue it again while it waits for a worker.
                $platform->forceFill(['last_sync_started_at' => now()])->save();
                SyncPlatformJob::dispatch($platform->id, $full, $accept);

                continue;
            }

            try {
                $r = $sync->sync($platform, $full, $accept);
                $this->info("{$platform->name}: {$r['created']} new, {$r['updated']} updated, {$r['unchanged']} unchanged, {$r['removed']} removed, {$r['skipped']} skipped"
                    .($r['contacts'] !== null ? ", contacts: {$r['contacts']['contacts']} synced, {$r['contacts']['skipped']} without contact details" : ''));
            } catch (PlatformFeedException $e) {
                $failed++;
                $this->warn("{$platform->name}: {$e->getMessage()}");
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                $platform->forceFill(['last_error' => Str::limit('Unexpected error while syncing. It will be tried again.', 300, '')])->save();
                $this->warn("{$platform->name}: unexpected error (logged)");
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
