<?php

namespace App\Http\Controllers;

use App\Http\Page;
use App\Jobs\WriteWeeklyReport;
use App\Models\Project;
use App\Models\WeeklyReport;
use App\Services\Reports\WeeklyFacts;
use App\Services\Reports\WeeklyReportWriter;
use App\Services\Reports\WeeklyReports;
use App\Traits\HasProjectScope;
use Illuminate\Http\Request;

/**
 * Weekly reports (docs/plan-drawings.md, step 4.3): the week's facts per
 * zone from the records, Claude's write-up of them, sent to the people on
 * the project.
 */
class ReportController extends Controller
{
    use HasProjectScope;

    public function index(Request $request)
    {
        $projects = $this->getClientProjects();

        return Page::render('Reports/Index', [
            'reports' => WeeklyReport::whereIn('project_id', $projects->pluck('id'))
                ->orderByDesc('week_start')->take(100)->get()
                ->map(fn (WeeklyReport $r) => [
                    'id' => $r->id,
                    'project_id' => $r->project_id,
                    'week_start' => $r->week_start->toDateString(),
                    'week_end' => $r->week_end->toDateString(),
                    'status' => $r->status,
                    'overall' => $r->summary['overall'] ?? null,
                    'totals' => $r->facts['totals'] ?? [],
                    'currency' => $r->facts['project']['currency'] ?? 'KES',
                    'sent_at' => $r->sent_at?->toIso8601String(),
                    // When the facts were counted: an unsent report keeps the numbers of that moment.
                    'counted_at' => $r->updated_at?->toIso8601String(),
                ])->values(),
            'projects' => $projects,
            'automatic' => Project::whereIn('id', $projects->pluck('id'))->where('weekly_report_auto', true)->pluck('id')->values(),
            'thisWeek' => WeeklyFacts::weekStart()->toDateString(),
            // Last week is the whole week to report on; this week is only so far.
            'lastWeek' => WeeklyFacts::weekStart()->subWeek()->toDateString(),
        ]);
    }

    /** This week's report for a project: its facts now, and Claude's write-up after the response. */
    public function store(Request $request, WeeklyReports $reports, WeeklyReportWriter $writer)
    {
        $data = $request->validate([
            'project_id' => 'required|exists:projects,id,deleted_at,NULL',
            'week' => 'nullable|date',
        ]);
        $project = Project::findOrFail($data['project_id']);
        $this->authorize('update', $project);

        $report = $reports->prepare($project, WeeklyFacts::weekStart($data['week'] ?? null), $request->user()->id);
        if ($report->status === 'writing') {
            WriteWeeklyReport::dispatch($report)->afterResponse();
        }

        return redirect()->route('reports.show', $report)->with('success', $writer->available()
            ? 'The facts are in. Claude is writing them up.'
            : 'Report made from the records.');
    }

    /** Whether the project's report is written and sent by itself each Monday: the project's owners decide. */
    public function automatic(Request $request, Project $project)
    {
        $this->authorize('share', $project);
        $data = $request->validate(['auto' => 'required|boolean']);

        $project->update(['weekly_report_auto' => $data['auto']]);

        return redirect()->back()->with('success', $data['auto']
            ? 'Each Monday morning, last week\'s report goes to everyone on the project.'
            : 'Weekly reports are written and sent by hand again.');
    }

    public function show(Request $request, WeeklyReport $report)
    {
        $project = $report->project;
        abort_unless($project && $project->roleFor($request->user()) !== null, 403);

        return Page::render('Reports/Show', [
            'report' => [
                'id' => $report->id,
                'project_id' => $report->project_id,
                'project_name' => $project->name,
                'week_start' => $report->week_start->toDateString(),
                'week_end' => $report->week_end->toDateString(),
                'facts' => $report->facts,
                'summary' => $report->summary,
                'status' => $report->status,
                'error' => $report->error,
                'sent_at' => $report->sent_at?->toIso8601String(),
                'sent_to' => $report->sent_to,
            ],
            'recipients' => $project->members()->count(),
            'can' => ['update' => $request->user()->can('update', $project)],
        ]);
    }

    /** To everyone on the project: in the app, by email, and on WhatsApp where Meta allows it. */
    public function send(Request $request, WeeklyReport $report, WeeklyReports $reports)
    {
        $this->authorize('update', $report->project);

        if ($report->status === 'writing') {
            return redirect()->back()->with('error', 'Claude is still writing it up. Send it when it is done.');
        }

        $count = $reports->send($report);

        return redirect()->back()->with('success', sprintf('Sent to %d %s', $count, $count === 1 ? 'person' : 'people'));
    }
}
