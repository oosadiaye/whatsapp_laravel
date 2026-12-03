<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Every person and where their cards stand, across all live boards.
 *
 * Read-only. Unlike BoardReport (one board) this answers the manager's
 * "who has what, and how is it going" without opening each board in turn.
 *
 * A card with several assignees counts once for each of them, so the per-person
 * rows can sum to more than the number of cards; the unassigned pile is its own
 * row so work nobody owns stays visible.
 */
class TeamTaskReport
{
    /** Bucket for a card sitting in a column that has since been deleted. */
    public const OTHER = 'other';

    /**
     * @param  ?string  $from  Y-m-d, cards created on or after this business-timezone day
     * @param  ?string  $to  Y-m-d, cards created on or before this business-timezone day
     */
    public function __construct(
        private readonly ?int $boardId = null,
        private readonly ?string $from = null,
        private readonly ?string $to = null,
    ) {}

    /**
     * The board columns, in display order, as slug => details.
     *
     * @return array<string, array{name: string, color: string, completed: bool, limit: int|null}>
     */
    public function columns(): array
    {
        return TaskStatus::columns();
    }

    /**
     * One row per person (busiest first) plus an Unassigned row when needed.
     *
     * @return list<array{user: ?User, name: string, counts: array<string,int>, open: int, overdue: int, completed: int, total: int}>
     */
    public function rows(): array
    {
        $columns = $this->columns();
        $completed = TaskStatus::completedSlugs();

        $tasks = Task::query()
            ->whereHas('board', fn ($board) => $board->live())
            ->when($this->boardId !== null, fn ($q) => $q->where('board_id', $this->boardId))
            ->when($this->from !== null, fn ($q) => $q->where('created_at', '>=', $this->dayStart($this->from)))
            ->when($this->to !== null, fn ($q) => $q->where('created_at', '<', $this->dayStart($this->to)->addDay()))
            ->with('assignees:id,name')
            ->get(['id', 'status', 'due_at']);

        $blank = fn (): array => ['counts' => [], 'open' => 0, 'overdue' => 0, 'completed' => 0, 'total' => 0];
        $buckets = [];
        $unassigned = $blank();

        $bump = function (array $bucket, Task $task) use ($columns, $completed): array {
            $slug = array_key_exists((string) $task->status, $columns) ? (string) $task->status : self::OTHER;
            $bucket['counts'][$slug] = ($bucket['counts'][$slug] ?? 0) + 1;
            $bucket['total']++;

            if (in_array((string) $task->status, $completed, true)) {
                $bucket['completed']++;

                return $bucket;
            }

            $bucket['open']++;
            if ($task->due_at !== null && $task->due_at->isPast()) {
                $bucket['overdue']++;
            }

            return $bucket;
        };

        $names = [];
        foreach ($tasks as $task) {
            if ($task->assignees->isEmpty()) {
                $unassigned = $bump($unassigned, $task);

                continue;
            }
            foreach ($task->assignees as $user) {
                $names[$user->id] = $user;
                $buckets[$user->id] = $bump($buckets[$user->id] ?? $blank(), $task);
            }
        }

        $rows = [];
        foreach ($buckets as $userId => $bucket) {
            $rows[] = ['user' => $names[$userId], 'name' => (string) $names[$userId]->name, ...$bucket];
        }
        if ($unassigned['total'] > 0) {
            $rows[] = ['user' => null, 'name' => 'Unassigned', ...$unassigned];
        }

        // Busiest first; name breaks ties so the order is stable between renders.
        usort($rows, fn (array $a, array $b): int => [$b['open'], $b['total'], $a['name']] <=> [$a['open'], $a['total'], $b['name']]);

        return $rows;
    }

    private function dayStart(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date, config('app.business_timezone'))->startOfDay()->utc();
    }
}
