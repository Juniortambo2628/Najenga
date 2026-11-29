<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTimelineRequest;
use App\Http\Requests\UpdateTimelineRequest;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Photo;
use App\Models\ProjectTimeline;
use App\Traits\HasProjectScope;
use Illuminate\Http\Request;
use App\Http\Page;

class ProjectTimelineController extends Controller
{
    use HasProjectScope;

    public function index(Request $request)
    {
        $projectId = $request->input('project_id');

        $user = $request->user();
        $timelines = ProjectTimeline::whereHas('project', fn ($q) => $q->accessibleBy($user));

        $expenses = Expense::visibleTo($user)->with('project:id,name');
        $photos = Photo::visibleTo($user)->with('project:id,name');
        $documents = Document::visibleTo($user)->with('project:id,name');

        if ($projectId) {
            $timelines->where('project_id', $projectId);
            $expenses->where('project_id', $projectId);
            $photos->where('project_id', $projectId);
            $documents->where('project_id', $projectId);
        }

        return Page::render('Timeline', [
            'zones' => $this->getEditableZones(),
            'timelines' => $timelines
                ->with('zone:id,name')
                ->withCount(['checkpoints', 'checkpoints as checkpoints_signed_count' => fn ($q) => $q->whereNotNull('signed_off_at')])
                ->orderBy('start_date', 'desc')
                ->get(),
            'expenses' => $expenses->orderBy('expense_date', 'desc')->get()->map(fn ($e) => [
                'id' => $e->id,
                'title' => $e->title,
                'amount' => (float) $e->amount,
                'currency' => $e->currency,
                'category' => $e->category,
                'status' => $e->status,
                'date' => $e->expense_date?->format('Y-m-d'),
                'time' => $e->time,
                'project_id' => $e->project_id,
                'project_name' => $e->project?->name ?? 'N/A',
                'recipient' => $e->recipient,
                'payment_method' => $e->payment_method,
            ]),
            'photos' => $photos->orderBy('photo_date', 'desc')->orderBy('taken_at', 'desc')->get()->map(fn ($p) => [
                'id' => $p->id,
                'title' => $p->title,
                'file_path' => $p->file_path,
                'category' => $p->category,
                'date' => $p->photo_date?->format('Y-m-d'),
                'location' => $p->location,
                'project_id' => $p->project_id,
                'project_name' => $p->project?->name ?? 'N/A',
                'is_featured' => $p->is_featured,
            ]),
            'documents' => $documents->orderBy('document_date', 'desc')->get()->map(fn ($d) => [
                'id' => $d->id,
                'title' => $d->title,
                'file_path' => $d->file_path,
                'category' => $d->category,
                'date' => $d->document_date?->format('Y-m-d'),
                'project_id' => $d->project_id,
                'project_name' => $d->project?->name ?? 'N/A',
            ]),
            'projects' => $this->getClientProjects(),
        ]);
    }

    public function create(Request $request)
    {
        $zones = $this->getEditableZones();
        // From a zone's page (?zone=ID): that zone and its project, picked.
        $zone = $zones->firstWhere('id', $request->integer('zone'));

        return Page::render('Timeline/Create', [
            'projects' => $this->getEditableProjects(),
            'zones' => $zones,
            'zone' => $zone ? ['id' => $zone->id, 'project_id' => $zone->project_id] : null,
        ]);
    }

    public function store(StoreTimelineRequest $request)
    {
        ProjectTimeline::create($request->validated());

        return redirect()->back()->with('success', 'Timeline event added successfully');
    }

    public function show(ProjectTimeline $timeline)
    {
        $this->authorize('view', $timeline);

        $user = auth()->user();
        $timeline->load(['project:id,name,client_id,currency', 'zone:id,name', 'paymentExpense:id', 'paymentReleasedBy', 'checkpoints.photo', 'checkpoints.doneBy', 'checkpoints.signedOffBy']);
        $canUpdate = $user->can('update', $timeline);

        return Page::render('Timeline/Show', [
            'timeline' => [
                ...$timeline->only(['id', 'title', 'description', 'project_id', 'zone_id', 'status', 'priority']),
                'start_date' => $timeline->start_date?->format('Y-m-d'),
                'end_date' => $timeline->end_date?->format('Y-m-d'),
                'project' => $timeline->project ? ['id' => $timeline->project->id, 'name' => $timeline->project->name] : null,
                'zone' => $timeline->zone ? ['id' => $timeline->zone->id, 'name' => $timeline->zone->name] : null,
                'currency' => $timeline->project?->currency ?? 'KES',
                'payment' => $timeline->payment_amount !== null && (float) $timeline->payment_amount > 0 ? [
                    'amount' => (float) $timeline->payment_amount,
                    'released_at' => $timeline->payment_released_at?->toIso8601String(),
                    'released_by' => $timeline->paymentReleasedBy?->name,
                    'expense_id' => $timeline->payment_expense_id,
                    'blocker' => $timeline->paymentBlocker(),
                ] : null,
            ],
            'checkpoints' => $timeline->checkpoints->map(fn ($checkpoint) => [
                'id' => $checkpoint->id,
                'title' => $checkpoint->title,
                'requires_photo' => $checkpoint->requires_photo,
                'state' => $checkpoint->state(),
                'note' => $checkpoint->note,
                'photo' => $checkpoint->photo ? [
                    'id' => $checkpoint->photo->id,
                    'title' => $checkpoint->photo->title,
                    'thumb_url' => $checkpoint->photo->thumb_url,
                ] : null,
                'done_at' => $checkpoint->done_at?->toIso8601String(),
                'done_by' => $checkpoint->doneBy?->name,
                'signed_off_at' => $checkpoint->signed_off_at?->toIso8601String(),
                'signed_off_by' => $checkpoint->signedOffBy?->name,
                'expected_mm' => $checkpoint->expected_mm,
                'tolerance_mm' => $checkpoint->expected_mm !== null ? ($checkpoint->tolerance_mm ?? \App\Models\MilestoneCheckpoint::DEFAULT_TOLERANCE_MM) : null,
                'measured_mm' => $checkpoint->measured_mm,
                'deviation_mm' => $checkpoint->deviationMm(),
                'out_of_tolerance' => $checkpoint->outOfTolerance(),
                'photo_check' => [
                    'status' => $checkpoint->photo_check_status,
                    'verdict' => $checkpoint->photo_check_verdict,
                    'note' => $checkpoint->photo_check_note,
                ],
            ])->values(),
            // The photos a checkpoint's evidence can be chosen from: the zone's first.
            'photos' => $canUpdate && $timeline->project
                ? $timeline->project->photos()
                    ->when($timeline->zone_id, fn ($q) => $q->orderByRaw('zone_id = ? desc', [$timeline->zone_id]))
                    ->latest('photo_date')->latest('id')
                    ->take(60)
                    ->get()
                    ->map(fn ($photo) => ['id' => $photo->id, 'title' => $photo->title, 'thumb_url' => $photo->thumb_url])
                    ->values()
                : [],
            'can' => [
                'update' => $canUpdate,
                'sign_off' => $timeline->project && (int) $timeline->project->client_id === (int) $user->id,
                'check_photo' => app(\App\Services\Checkpoints\CheckpointPhotoChecker::class)->available(),
            ],
        ]);
    }

    public function update(UpdateTimelineRequest $request, ProjectTimeline $timeline)
    {
        $this->authorize('update', $timeline);

        $data = $request->validated();
        // A released payment is an expense now: its amount stays as it was.
        if ($timeline->payment_released_at) {
            unset($data['payment_amount']);
        }
        $timeline->update($data);

        return redirect()->back()->with('success', 'Timeline event updated successfully');
    }

    public function edit(ProjectTimeline $timeline)
    {
        $this->authorize('update', $timeline);

        return Page::render('Timeline/Edit', [
            'timeline' => $timeline,
            'projects' => $this->getEditableProjects(),
            'zones' => $this->getEditableZones(),
        ]);
    }

    public function destroy(ProjectTimeline $timeline)
    {
        $this->authorize('delete', $timeline);

        $timeline->delete();

        return redirect()->back()->with('success', 'Timeline event deleted successfully');
    }
}
