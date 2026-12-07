<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Board;
use App\Models\Task;
use App\Models\User;
use App\Support\TeamTaskReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The team task report: every person and where their cards stand, across boards.
 */
class TeamTaskReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(TaskStatusSeeder::class);
        $this->admin = User::factory()->create(['is_active' => true, 'name' => 'Ada Admin']);
        $this->admin->assignRole('admin');
    }

    private function board(string $name = 'Support', bool $archived = false): Board
    {
        return Board::create([
            'user_id' => $this->admin->id,
            'name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'color' => '#6366f1',
            'archived_at' => $archived ? now() : null,
        ]);
    }

    /** @param  list<User>  $assignees */
    private function card(Board $board, string $status, array $assignees = [], ?string $due = null, ?string $createdAt = null): Task
    {
        $task = Task::create([
            'user_id' => $this->admin->id,
            'board_id' => $board->id,
            'title' => 'A card',
            'status' => $status,
            'position' => (int) Task::where('board_id', $board->id)->where('status', $status)->max('position') + 1,
            'priority' => Task::PRIORITY_NORMAL,
            'due_at' => $due,
        ]);
        $task->assignees()->sync(array_map(fn (User $u) => $u->id, $assignees));
        if ($createdAt !== null) {
            $task->forceFill(['created_at' => $createdAt])->saveQuietly();
        }

        return $task;
    }

    private function rowFor(array $rows, string $name): array
    {
        foreach ($rows as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }
        $this->fail("No row for {$name}");
    }

    public function test_counts_each_persons_cards_by_status_across_boards(): void
    {
        $bob = User::factory()->create(['name' => 'Bob']);
        $a = $this->board('A');
        $b = $this->board('B');
        $this->card($a, 'todo', [$bob]);
        $this->card($b, 'todo', [$bob]);
        $this->card($b, 'done', [$bob]);
        $this->card($a, 'todo', []);

        $rows = (new TeamTaskReport)->rows();

        $bobRow = $this->rowFor($rows, 'Bob');
        $this->assertSame(2, $bobRow['counts']['todo']);
        $this->assertSame(1, $bobRow['counts']['done']);
        $this->assertSame(2, $bobRow['open']);
        $this->assertSame(3, $bobRow['total']);
        $this->assertSame(1, $this->rowFor($rows, 'Unassigned')['total']);
    }

    public function test_overdue_ignores_finished_cards_and_archived_boards_are_excluded(): void
    {
        $bob = User::factory()->create(['name' => 'Bob']);
        $live = $this->board('Live');
        $old = $this->board('Old', archived: true);
        $this->card($live, 'todo', [$bob], now()->subDay()->toDateTimeString());
        $this->card($live, 'done', [$bob], now()->subDay()->toDateTimeString());
        $this->card($old, 'todo', [$bob]);

        $row = $this->rowFor((new TeamTaskReport)->rows(), 'Bob');

        $this->assertSame(1, $row['overdue']);
        $this->assertSame(2, $row['total']);
    }

    public function test_filters_by_board_and_created_date(): void
    {
        $bob = User::factory()->create(['name' => 'Bob']);
        $a = $this->board('A');
        $b = $this->board('B');
        $this->card($a, 'todo', [$bob], null, '2026-11-10 10:00:00');
        $this->card($b, 'todo', [$bob], null, '2026-11-20 10:00:00');

        $byBoard = (new TeamTaskReport($b->id))->rows();
        $this->assertSame(1, $this->rowFor($byBoard, 'Bob')['total']);

        $byDate = (new TeamTaskReport(null, '2026-11-15', '2026-11-30'))->rows();
        $this->assertSame(1, $this->rowFor($byDate, 'Bob')['total']);
    }

    public function test_a_card_with_two_assignees_counts_for_each(): void
    {
        $bob = User::factory()->create(['name' => 'Bob']);
        $cy = User::factory()->create(['name' => 'Cy']);
        $this->card($this->board(), 'todo', [$bob, $cy]);

        $rows = (new TeamTaskReport)->rows();

        $this->assertSame(1, $this->rowFor($rows, 'Bob')['total']);
        $this->assertSame(1, $this->rowFor($rows, 'Cy')['total']);
    }

    public function test_the_page_needs_the_report_permission_and_shows_users_and_statuses(): void
    {
        $bob = User::factory()->create(['name' => 'Bob Builder']);
        $this->card($this->board(), 'todo', [$bob]);

        $this->actingAs($this->admin)->get(route('tasks.report'))
            ->assertOk()
            ->assertSee('Bob Builder')
            ->assertSee('Overdue');

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole('agent');
        $this->actingAs($agent)->get(route('tasks.report'))->assertForbidden();
    }

    public function test_the_board_filter_works_over_http(): void
    {
        // Regression: ?board=ID arrives as a string and crashed the ?int constructor (500).
        $bob = User::factory()->create(['name' => 'Bob']);
        $cy = User::factory()->create(['name' => 'Cy']);
        $a = $this->board('A');
        $this->card($a, 'todo', [$bob]);
        $this->card($this->board('B'), 'todo', [$cy]);

        $this->actingAs($this->admin)->get(route('tasks.report', ['board' => (string) $a->id]))
            ->assertOk()->assertSee('Bob')->assertDontSee('>Cy<', false);
        $this->actingAs($this->admin)->get(route('tasks.report.export', ['board' => (string) $a->id]))->assertOk();
    }

    public function test_rejects_bad_filters_and_exports_csv(): void
    {
        $bob = User::factory()->create(['name' => '=HYPERLINK("x")']);
        $this->card($this->board(), 'todo', [$bob]);

        $this->actingAs($this->admin)->get(route('tasks.report', ['board' => 99999]))->assertSessionHasErrors('board');
        $this->actingAs($this->admin)->get(route('tasks.report', ['from' => '2026-12-31', 'to' => '2026-01-01']))->assertSessionHasErrors('to');

        $csv = $this->actingAs($this->admin)->get(route('tasks.report.export'))->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $body = $csv->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $body); // formula neutralised
        $this->assertStringContainsString('Person', $body);
    }

    public function test_the_tasks_menu_links_to_the_report_only_for_those_allowed(): void
    {
        $this->actingAs($this->admin)->get(route('tasks.mine'))->assertSee(route('tasks.report'), false);

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole('agent');
        $this->actingAs($agent)->get(route('tasks.mine'))->assertDontSee(route('tasks.report'), false);
    }
}
