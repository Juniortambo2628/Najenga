<?php

namespace App\Http\Controllers;

use App\Http\Page;
use App\Jobs\WriteWeeklyReport;
use App\Models\Project;
use App\Models\WeeklyReport;
use App\Notifications\WeeklyReportNotification;
use App\Services\Reports\WeeklyFacts;
use App\Services\Reports\WeeklyReportWriter;
use App\Traits\HasProjectScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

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
                ])->values(),
            'projects' => $projects,
            'thisWeek' => WeeklyFacts::weekStart()->toDateString(),
        ]);
    }

    /** This week's report for a project: its facts now, and Claude's write-up after the response. */
    public function store(Request $request, WeeklyReportWriter $writer)
    {
        $data = $request->validate([
            'project_id' => 'required|exists:projects,id,deleted_at,NULL',
            'week' => 'nullable|date',
        ]);
        $project = Project::findOrFail($data['project_id']);
        $this->authorize('update', $project);

        $start = WeeklyFacts::weekStart($data['week'] ?? null);
        // Compared as a date: the column can hold "2026-11-23" or "2026-11-23 00:00:00".
        $report = WeeklyReport::where('project_id', $project->id)->whereDate('week_start', $start->toDateString())->first()
            ?? new WeeklyReport(['project_id' => $project->id, 'week_start' => $start->toDateString()]);
        $report->fill(
            [
                'user_id' => $request->user()->id,
                'week_end' => $start->addDays(6)->toDateString(),
                'facts' => WeeklyFacts::for($project, $start),
                'summary' => null,
                'error' => null,
                'status' => $writer->available() ? 'writing' : 'facts',
            ],
        )->save();
        if ($writer->available()) {
            WriteWeeklyReport::dispatch($report)->afterResponse();
        }

        return redirect()->route('reports.show', $report)->with('success', $writer->available()
            ? 'The facts are in. Claude is writing them up.'
            : 'Report made from the records.');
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
    public function send(Request $request, WeeklyReport $report)
    {
        $this->authorize('update', $report->project);

        if ($report->status === 'writing') {
            return redirect()->back()->with('error', 'Claude is still writing it up. Send it when it is done.');
        }

        $people = $report->project->members();
        Notification::send($people, new WeeklyReportNotification($report));
        $report->update(['sent_at' => now(), 'sent_to' => $people->count()]);

        return redirect()->back()->with('success', sprintf('Sent to %d %s', $people->count(), $people->count() === 1 ? 'person' : 'people'));
    }
}
