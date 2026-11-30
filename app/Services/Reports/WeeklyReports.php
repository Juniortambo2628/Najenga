<?php

namespace App\Services\Reports;

use App\Models\Project;
use App\Models\WeeklyReport;
use App\Notifications\WeeklyReportNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Making and sending a project's weekly report, for the reports page and the
 * Monday run alike.
 */
class WeeklyReports
{
    public function __construct(private WeeklyReportWriter $writer)
    {
    }

    /**
     * The week's report with its facts worked out afresh. `status` is
     * "writing" when Claude is to write it up (the caller decides when),
     * else "facts".
     */
    public function prepare(Project $project, CarbonImmutable $start, ?int $userId = null): WeeklyReport
    {
        // Compared as a date: the column can hold "2026-11-23" or "2026-11-23 00:00:00".
        $report = WeeklyReport::where('project_id', $project->id)->whereDate('week_start', $start->toDateString())->first()
            ?? new WeeklyReport(['project_id' => $project->id, 'week_start' => $start->toDateString()]);
        $report->fill([
            'user_id' => $userId,
            'week_end' => $start->addDays(6)->toDateString(),
            'facts' => WeeklyFacts::for($project, $start),
            'summary' => null,
            'error' => null,
            'status' => $this->writer->available() ? 'writing' : 'facts',
        ])->save();

        return $report;
    }

    /** Claude writes it up now; a failure is kept on the report. */
    public function writeUp(WeeklyReport $report): WeeklyReport
    {
        try {
            $report->update(['status' => 'written', 'summary' => $this->writer->write($report->facts), 'error' => null]);
        } catch (Throwable $e) {
            $report->update(['status' => 'failed', 'error' => $e->getMessage()]);
        }

        return $report;
    }

    /** To everyone on the project; how many that was. */
    public function send(WeeklyReport $report): int
    {
        $people = $report->project->members();
        Notification::send($people, new WeeklyReportNotification($report));
        $report->update(['sent_at' => now(), 'sent_to' => $people->count()]);

        return $people->count();
    }
}
