<?php

declare(strict_types=1);

namespace App\Support\Navigation;

use App\Models\Meeting;
use App\Models\Task;
use App\Models\User;
use App\Services\Leads\Outreach\LeadAttention;

/**
 * Server-side counts for the badges that are not live in the browser.
 *
 * "unread" and "missed-calls" are refreshed client-side by the realtime pulse (bqBadgeWatcher), so they have no
 * server count here. The others are computed per render, and only for the module that is on screen.
 */
final class NavBadges
{
    /** Badge keys the browser keeps fresh on its own. */
    public const LIVE = ['unread', 'missed-calls'];

    public static function isLive(string $badge): bool
    {
        return in_array($badge, self::LIVE, true);
    }

    public static function count(string $badge, ?User $user): int
    {
        if ($user === null || self::isLive($badge)) {
            return 0;
        }

        return match ($badge) {
            'lead-attention' => (int) LeadAttention::counts()['total'],
            'meetings-today' => self::meetingsToday($user),
            'tasks-open' => (int) Task::openAssignedCount($user->getKey()),
            default => 0,
        };
    }

    private static function meetingsToday(User $user): int
    {
        $zone = config('app.business_timezone');

        return Meeting::query()->scheduled()->involving((int) $user->getKey())
            ->whereBetween('starts_at', [now($zone)->startOfDay()->utc(), now($zone)->endOfDay()->utc()])
            ->where('ends_at', '>', now())
            ->count();
    }
}
