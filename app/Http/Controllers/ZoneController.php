<?php

namespace App\Http\Controllers;

use App\Http\Page;
use App\Http\Requests\StoreZoneRequest;
use App\Http\Requests\UpdateZoneRequest;
use App\Models\FloorPlan;
use App\Models\PlanPin;
use App\Models\Project;
use App\Models\ProjectTimeline;
use App\Models\ProjectZone;
use App\Traits\HasProjectScope;
use Illuminate\Http\Request;

/**
 * A project's zones (Kitchen, Living room, Garden): each one's spending,
 * milestones and checkpoints (docs/plan-drawings.md, phase 1).
 */
class ZoneController extends Controller
{
    use HasProjectScope;

    /** Every zone of every project you can see; the page shows the switcher's project. */
    public function index(Request $request)
    {
        $user = $request->user();
        $projects = Project::accessibleBy($user)->get(['id', 'currency'])->keyBy('id');

        $zones = ProjectZone::whereIn('project_id', $projects->keys())
            ->withProgress()
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return Page::render('Zones/Index', [
            'zones' => $zones->map->toSummary()->values(),
            'plans' => FloorPlan::whereIn('project_id', $projects->keys())
                ->orderBy('position')->orderBy('id')->get()
                ->map(fn (FloorPlan $plan) => FloorPlanController::present($plan))->values(),
            'projects' => $this->getClientProjects()->map(fn (array $project) => [
                ...$project,
                'currency' => $projects[$project['id']]->currency ?? 'KES',
            ])->values(),
        ]);
    }

    public function show(Request $request, ProjectZone $zone)
    {
        $this->authorize('view', $zone);

        $zone->load('project');
        $summary = ProjectZone::whereKey($zone->id)->withProgress()->first()->toSummary();

        return Page::render('Zones/Show', [
            'zone' => [
                ...$summary,
                'project' => ['id' => $zone->project->id, 'name' => $zone->project->name, 'currency' => $zone->project->currency ?? 'KES'],
            ],
            // The floor plan with this zone's room on it, to show where it is.
            'plan' => ($plan = FloorPlan::where('project_id', $zone->project_id)->get()
                ->first(fn (FloorPlan $p) => collect($p->roomList())->contains('zone_id', $zone->id)))
                ? FloorPlanController::present($plan) : null,
            // Open pins only, as the map draws them.
            'pins' => PlanPin::where('zone_id', $zone->id)->with(['photo', 'task', 'user'])->latest('id')->take(50)->get()
                ->reject(fn (PlanPin $pin) => $pin->isResolved())->take(20)
                ->map(fn (PlanPin $pin) => [...$pin->present(), 'floor_plan_id' => $pin->floor_plan_id])->values(),
            'planZones' => $plan ? ProjectZone::where('project_id', $zone->project_id)->withProgress()->get()->map->toSummary()->values() : [],
            'milestones' => $zone->milestones()
                ->withCount(['checkpoints', 'checkpoints as checkpoints_signed_count' => fn ($q) => $q->whereNotNull('signed_off_at')])
                ->orderBy('start_date')
                ->get()
                ->map(fn (ProjectTimeline $milestone) => [
                    'id' => $milestone->id,
                    'title' => $milestone->title,
                    'status' => $milestone->status,
                    'start_date' => $milestone->start_date?->format('Y-m-d'),
                    'end_date' => $milestone->end_date?->format('Y-m-d'),
                    'checkpoints' => $milestone->checkpoints_count,
                    'checkpoints_signed' => $milestone->checkpoints_signed_count,
                    'payment_amount' => $milestone->payment_amount !== null ? (float) $milestone->payment_amount : null,
                    'payment_released' => $milestone->payment_released_at !== null,
                ]),
            'photos' => $zone->photos()->latest('photo_date')->latest('id')->take(12)->get()
                ->map(fn ($photo) => ['id' => $photo->id, 'title' => $photo->title, 'thumb_url' => $photo->thumb_url]),
            'expenses' => $zone->expenses()->latest('expense_date')->latest('id')->take(8)->get()
                ->map(fn ($expense) => [
                    'id' => $expense->id,
                    'title' => $expense->title,
                    'amount' => (float) $expense->amount,
                    'currency' => $expense->currency,
                    'date' => $expense->expense_date?->format('Y-m-d'),
                ]),
            'tasks' => $zone->tasks()->where('status', 'open')
                ->orderByRaw('CASE WHEN due_on IS NULL THEN 1 ELSE 0 END')->orderBy('due_on')->take(8)->get()
                ->map(fn ($task) => ['id' => $task->id, 'title' => $task->title, 'due_on' => $task->due_on?->toDateString(), 'priority' => $task->priority]),
            'documents' => $zone->documents()->latest()->take(8)->get(['id', 'title', 'category'])
                ->map(fn ($doc) => ['id' => $doc->id, 'title' => $doc->title, 'category' => $doc->category]),
            'can' => ['update' => $request->user()->can('update', $zone)],
        ]);
    }

    public function store(StoreZoneRequest $request)
    {
        $data = $request->validated();
        $data['position'] = (int) ProjectZone::where('project_id', $data['project_id'])->max('position') + 1;

        ProjectZone::create($data);

        return redirect()->back()->with('success', 'Zone added');
    }

    public function update(UpdateZoneRequest $request, ProjectZone $zone)
    {
        $zone->update($request->validated());

        return redirect()->back()->with('success', 'Zone updated');
    }

    public function destroy(ProjectZone $zone)
    {
        $this->authorize('delete', $zone);

        $zone->delete();

        return redirect()->route('zones.index')->with('success', 'Zone deleted. Its records stay in the project.');
    }
}
