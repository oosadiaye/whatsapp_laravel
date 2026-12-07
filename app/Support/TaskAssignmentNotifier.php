<?php

declare(strict_types=1);

namespace App\Support;

use App\Mail\TaskAssignedMail;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Emails a person when a card is handed to them.
 *
 * One call per person newly attached, from the place that attaches them, rather
 * than inferred later from the activity log: "who was just added" is only known
 * at the moment of the toggle, and a diff afterwards cannot tell a re-assignment
 * from an assignment that was already there.
 *
 * Skipped for the person doing the assigning (assigning yourself needs no
 * mail), for deactivated accounts, for accounts with no address, and for anyone
 * who turned task email off.
 */
final class TaskAssignmentNotifier
{
    public function notify(Task $task, User $assignee, ?User $assigner): bool
    {
        if ($assigner !== null && (int) $assigner->id === (int) $assignee->id) {
            return false;
        }

        if (! $assignee->is_active || blank($assignee->email)) {
            return false;
        }

        if (! $assignee->wantsTaskNotificationsFor('assigned')) {
            return false;
        }

        // The email is a courtesy; the card is already saved. A broken mail setup
        // (e.g. MAIL_MAILER set to a host name) must not turn assigning someone
        // into a 500 after the task exists — log it loudly and carry on.
        try {
            Mail::to($assignee)->queue(new TaskAssignedMail($task, $task->board, $assigner?->name));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }
}
