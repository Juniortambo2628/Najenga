<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\WeeklyReport;
use App\Services\Reports\WeeklyFacts;
use App\Services\Reports\WeeklyReports;
use Illuminate\Console\Command;

/**
 * Monday morning: last week's report, written and sent, for each project
 * whose owners turned that on (docs/plan-drawings.md, step 4.3). A week
 * already sent by hand isn't sent again.
 */
class SendWeeklyReports extends Command
{
    protected $signature = 'reports:send-weekly {--dry : Say which projects would get one, and send nothing}';

    protected $description = 'Write and send last week\'s report for projects that send theirs each Monday';

    public function handle(WeeklyReports $reports): int
    {
        $start = WeeklyFacts::weekStart()->subWeek();
        $sent = 0;

        foreach (Project::where('weekly_report_auto', true)->get() as $project) {
            $already = WeeklyReport::where('project_id', $project->id)->whereDate('week_start', $start->toDateString())->whereNotNull('sent_at')->exists();
            if ($already) {
                continue;
            }
            if ($this->option('dry')) {
                $this->line("Would send {$project->name}, week of {$start->toDateString()}");
                $sent++;

                continue;
            }

            $report = $reports->prepare($project, $start);
            if ($report->status === 'writing') {
                $reports->writeUp($report);
            }
            $reports->send($report);
            $sent++;
        }

        $this->info("Weekly reports: {$sent} project(s).");

        return self::SUCCESS;
    }
}
