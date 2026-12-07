<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Board;
use App\Support\Csv;
use App\Support\TeamTaskReport;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Team task report: each person's cards by status across every live board.
 * A plain GET page (filters live in the URL) behind the tasks.report permission.
 */
class TeamTaskReportController extends Controller
{
    public function show(Request $request): View
    {
        $filters = $this->filters($request);
        $report = new TeamTaskReport($filters['board'] ?? null, $filters['from'] ?? null, $filters['to'] ?? null);

        $rows = $report->rows();

        return view('tasks.report', [
            'columns' => $report->columns(),
            'rows' => $rows,
            'boards' => Board::query()->live()->orderBy('name')->get(['id', 'name']),
            'filters' => $filters,
            'hasFilters' => array_filter($filters, fn ($v) => filled($v)) !== [],
            'hasOther' => collect($rows)->contains(fn (array $r): bool => ($r['counts'][TeamTaskReport::OTHER] ?? 0) > 0),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $report = new TeamTaskReport($filters['board'] ?? null, $filters['from'] ?? null, $filters['to'] ?? null);
        $columns = $report->columns();
        $rows = $report->rows();

        return response()->streamDownload(function () use ($columns, $rows): void {
            $out = fopen('php://output', 'w');

            fputcsv($out, ['Person', ...array_map(fn (array $c): string => Csv::safe($c['name']), array_values($columns)), 'Other', 'Open', 'Overdue', 'Finished', 'Total']);
            foreach ($rows as $row) {
                fputcsv($out, [
                    // The person's display name is user-set: neutralise formula injection.
                    Csv::safe($row['name']),
                    ...array_map(fn (string $slug): int => $row['counts'][$slug] ?? 0, array_keys($columns)),
                    $row['counts'][TeamTaskReport::OTHER] ?? 0,
                    $row['open'], $row['overdue'], $row['completed'], $row['total'],
                ]);
            }
            fclose($out);
        }, 'team-task-report.csv', ['Content-Type' => 'text/csv']);
    }

    /** @return array{board?: ?int, from?: ?string, to?: ?string} */
    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'board' => ['nullable', 'integer', 'exists:boards,id'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        // Query strings arrive as strings; 'integer' validates but does not cast.
        if (filled($filters['board'] ?? null)) {
            $filters['board'] = (int) $filters['board'];
        }

        return $filters;
    }
}
