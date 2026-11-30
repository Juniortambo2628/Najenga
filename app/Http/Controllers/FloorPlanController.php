<?php

namespace App\Http\Controllers;

use App\Http\Page;
use App\Jobs\ReadFloorPlan;
use App\Models\FloorPlan;
use App\Models\Project;
use App\Models\ProjectZone;
use App\Rules\ZoneInProject;
use App\Services\FloorPlans\FloorPlanReader;
use App\Traits\AttachesMediaFromRequest;
use App\Traits\HasProjectScope;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Floor plans (docs/plan-drawings.md, phase 2): a plan as an image, its rooms
 * read by Claude or drawn by hand, each room one of the project's zones.
 */
class FloorPlanController extends Controller
{
    use AttachesMediaFromRequest, HasProjectScope;

    public function index(Request $request)
    {
        $projects = $this->getClientProjects();

        return Page::render('FloorPlans/Index', [
            'plans' => FloorPlan::whereIn('project_id', $projects->pluck('id'))
                ->orderBy('position')->orderBy('id')->get()
                ->map(fn (FloorPlan $plan) => self::present($plan)),
            'projects' => $projects,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'project_id' => 'required|exists:projects,id,deleted_at,NULL',
            'title' => 'required|string|max:191',
            'level' => 'nullable|integer|between:-3,30',
            // An image the browser sends: a PDF's first page drawn, or a new photo of the plan.
            // None when the plan is an image already uploaded (a document or a photo): it is used in place.
            'image' => 'required_without_all:document_id,photo_id|nullable|file|mimes:jpg,jpeg,png,webp|max:15360',
            'width' => 'nullable|integer|min:1|max:20000',
            'height' => 'nullable|integer|min:1|max:20000',
            'document_id' => ['nullable', 'integer', Rule::exists('documents', 'id')->where('project_id', $request->input('project_id'))->whereNull('deleted_at')],
            'photo_id' => ['nullable', 'integer', Rule::exists('photos', 'id')->where('project_id', $request->input('project_id'))->whereNull('deleted_at')],
        ], [
            'image.required_without_all' => 'Choose a PDF or a photo of the plan.',
        ]);
        $this->authorize('update', Project::findOrFail($data['project_id']));

        // An uploaded document used in place must be an image (a PDF comes as its page drawn).
        if (! $request->hasFile('image') && ! empty($data['document_id'])) {
            $mime = \App\Models\Document::find($data['document_id'])?->mime_type;
            if (! str_starts_with((string) $mime, 'image/')) {
                return back()->withErrors(['document_id' => 'A PDF needs its first page drawn: choose it again.']);
            }
        }

        $plan = FloorPlan::create([
            ...collect($data)->except('image')->all(),
            'level' => (int) ($data['level'] ?? 0),
            'user_id' => $request->user()->id,
            'rooms' => [],
            'position' => (int) FloorPlan::where('project_id', $data['project_id'])->max('position') + 1,
        ]);
        if ($request->hasFile('image')) {
            $this->attachUploadedFile($plan, $request->file('image'), 'plan');
        }

        return redirect()->route('floor-plans.show', $plan)->with('success', 'Floor plan added. Now mark its rooms.');
    }

    public function show(Request $request, FloorPlan $floorPlan, FloorPlanReader $reader)
    {
        $this->authorize('view', $floorPlan);

        $canUpdate = $request->user()->can('update', $floorPlan);

        return Page::render('FloorPlans/Show', [
            'plan' => self::present($floorPlan->load('project')),
            // The photos a photo pin can be chosen from, newest first.
            'photos' => $canUpdate
                ? $floorPlan->project->photos()->latest('photo_date')->latest('id')->take(60)->get()
                    ->map(fn ($photo) => ['id' => $photo->id, 'title' => $photo->title, 'thumb_url' => $photo->thumb_url])->values()
                : [],
            'zones' => ProjectZone::where('project_id', $floorPlan->project_id)->withProgress()
                ->orderBy('position')->orderBy('id')->get()->map->toSummary()->values(),
            'can' => [
                'update' => $canUpdate,
                'read' => $reader->available(),
            ],
        ]);
    }

    /**
     * The plan in 3D (docs/plan-drawings.md, phase 3): its rooms as walls,
     * and for each zone what the slider needs to show how far it was on any
     * day: its checkpoints' sign-off dates and its milestones.
     */
    public function view3d(FloorPlan $floorPlan)
    {
        $this->authorize('view', $floorPlan);
        $project = $floorPlan->project;

        $milestones = \App\Models\ProjectTimeline::where('project_id', $project->id)
            ->whereNotNull('zone_id')
            ->with('checkpoints:id,project_timeline_id,signed_off_at')
            ->get(['id', 'zone_id', 'title', 'status', 'start_date', 'end_date']);

        $zones = ProjectZone::where('project_id', $project->id)->orderBy('position')->orderBy('id')->get(['id', 'name'])
            ->map(function (ProjectZone $zone) use ($milestones) {
                $own = $milestones->where('zone_id', $zone->id);

                return [
                    'id' => $zone->id,
                    'name' => $zone->name,
                    'milestones' => $own->map(fn ($m) => [
                        'title' => $m->title,
                        'status' => $m->status,
                        'start_date' => $m->start_date?->format('Y-m-d'),
                        'end_date' => $m->end_date?->format('Y-m-d'),
                    ])->values(),
                    'checkpoints' => $own->flatMap(fn ($m) => $m->checkpoints->map(fn ($c) => $c->signed_off_at?->toDateString()))->values(),
                ];
            })->values();

        $today = now(config('app.display_timezone'))->toDateString();
        $starts = collect([$project->start_date?->format('Y-m-d'), $milestones->min(fn ($m) => $m->start_date?->format('Y-m-d')), $floorPlan->created_at?->toDateString()])->filter();
        $ends = collect([$today, $project->end_date?->format('Y-m-d'), $milestones->max(fn ($m) => $m->end_date?->format('Y-m-d'))])->filter();

        return Page::render('FloorPlans/View3d', [
            'plan' => self::present($floorPlan->load('project')),
            // The project's other floors, to stack with it.
            'floors' => FloorPlan::where('project_id', $project->id)->whereKeyNot($floorPlan->id)
                ->orderBy('level')->orderBy('position')->get()
                ->map(fn (FloorPlan $plan) => self::present($plan))->values(),
            'zones' => $zones,
            'range' => ['start' => $starts->min() ?? $today, 'end' => $ends->max(), 'today' => $today],
        ]);
    }

    public function update(Request $request, FloorPlan $floorPlan)
    {
        $this->authorize('update', $floorPlan);

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:191',
            'level' => 'sometimes|integer|between:-3,30',
            // Doors and windows: each a point on a wall, with its width in metres.
            'openings' => 'sometimes|array|max:400',
            'openings.*.key' => 'nullable|string|max:40',
            'openings.*.kind' => 'required|in:door,window',
            'openings.*.at' => 'required|array|size:2',
            'openings.*.at.*' => 'numeric|between:0,1',
            'openings.*.width_m' => 'nullable|numeric|between:0.3,6',
            'rooms' => 'sometimes|array|max:200',
            'rooms.*.key' => 'nullable|string|max:40',
            'rooms.*.name' => 'required|string|max:80',
            'rooms.*.zone_id' => ['nullable', 'integer', new ZoneInProject($floorPlan->project_id)],
            'rooms.*.area_m2' => 'nullable|numeric|min:0|max:100000',
            'rooms.*.outline' => 'required|array|min:3|max:100',
            'rooms.*.outline.*' => 'array|size:2',
            'rooms.*.outline.*.*' => 'numeric|between:0,1',
            // Rooms not yet in a zone each get a new zone of their own name.
            'create_zones' => 'boolean',
        ]);

        if (array_key_exists('rooms', $data)) {
            $position = (int) ProjectZone::where('project_id', $floorPlan->project_id)->max('position');
            $data['rooms'] = array_map(function (array $room) use ($request, $floorPlan, &$position) {
                $zoneId = $room['zone_id'] ?? null;
                if (! $zoneId && $request->boolean('create_zones')) {
                    $zoneId = ProjectZone::create(['project_id' => $floorPlan->project_id, 'name' => $room['name'], 'position' => ++$position])->id;
                }

                return [
                    'key' => ($room['key'] ?? null) ?: (string) Str::ulid(),
                    'name' => $room['name'],
                    'zone_id' => $zoneId ? (int) $zoneId : null,
                    'area_m2' => isset($room['area_m2']) ? (float) $room['area_m2'] : null,
                    'outline' => array_map(fn ($p) => [round((float) $p[0], 4), round((float) $p[1], 4)], $room['outline']),
                ];
            }, self::inOrder($data['rooms']));
        }

        if (array_key_exists('openings', $data)) {
            $data['openings'] = array_map(fn (array $o) => [
                'key' => ($o['key'] ?? null) ?: (string) Str::ulid(),
                'kind' => $o['kind'],
                'at' => [round((float) $o['at'][0], 4), round((float) $o['at'][1], 4)],
                'width_m' => isset($o['width_m']) ? round((float) $o['width_m'], 2) : null,
            ], self::inOrder($data['openings']));
        }

        $floorPlan->update(collect($data)->except('create_zones')->all());

        return redirect()->back()->with('success', 'Floor plan saved');
    }

    /** Claude reads the rooms, after the response is sent; the page follows read_status. */
    public function read(FloorPlan $floorPlan, FloorPlanReader $reader)
    {
        $this->authorize('update', $floorPlan);

        if (! $reader->available()) {
            return redirect()->back()->with('error', 'Reading plans needs an Anthropic API key on the server. You can still draw the rooms by hand.');
        }
        if ($floorPlan->read_status === 'reading' && $floorPlan->updated_at?->gt(now()->subMinutes(5))) {
            return redirect()->back()->with('error', 'Claude is already reading this plan.');
        }

        $floorPlan->update(['read_status' => 'reading', 'read_error' => null]);
        ReadFloorPlan::dispatch($floorPlan)->afterResponse();

        return redirect()->back()->with('success', 'Claude is reading the plan. This takes up to a minute.');
    }

    public function destroy(FloorPlan $floorPlan)
    {
        $this->authorize('delete', $floorPlan);

        $floorPlan->delete();

        return redirect()->route('floor-plans.index')->with('success', 'Floor plan deleted. Its zones stay.');
    }

    /**
     * A validated list in the order it was sent: validation builds it rule by
     * rule, so an item with an optional field filled can come before one without.
     */
    private static function inOrder(array $items): array
    {
        ksort($items);

        return array_values($items);
    }

    /** @return array<string, mixed> */
    public static function present(FloorPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'project_id' => $plan->project_id,
            'project_name' => $plan->project?->name,
            'title' => $plan->title,
            'level' => (int) $plan->level,
            'image_url' => $plan->image_url,
            'width' => $plan->width,
            'height' => $plan->height,
            'rooms' => $plan->roomList(),
            'openings' => $plan->openingList(),
            'read_status' => $plan->read_status,
            'read_error' => $plan->read_error,
            'read_at' => $plan->read_at?->toIso8601String(),
            'pins' => $plan->pins()->with(['photo', 'task', 'user'])->get()->map->present()->values(),
        ];
    }
}
