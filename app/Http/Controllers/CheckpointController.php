<?php

namespace App\Http\Controllers;

use App\Models\MilestoneCheckpoint;
use App\Models\Photo;
use App\Models\ProjectTimeline;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A milestone's checkpoints: added and marked done by the team (with a photo
 * where one is asked for), signed off by the project's client
 * (docs/plan-drawings.md, step 1.4).
 */
class CheckpointController extends Controller
{
    public function store(Request $request, ProjectTimeline $timeline)
    {
        $this->authorize('update', $timeline);

        $data = $request->validate([
            'title' => 'required|string|max:191',
            'requires_photo' => 'boolean',
        ]);

        $timeline->checkpoints()->create([
            ...$data,
            'requires_photo' => $request->boolean('requires_photo'),
            'position' => (int) $timeline->checkpoints()->max('position') + 1,
        ]);

        return redirect()->back()->with('success', 'Checkpoint added');
    }

    public function update(Request $request, MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('update', $checkpoint);

        $data = $request->validate([
            'title' => 'required|string|max:191',
            'requires_photo' => 'boolean',
        ]);

        $checkpoint->update([...$data, 'requires_photo' => $request->boolean('requires_photo')]);

        return redirect()->back()->with('success', 'Checkpoint updated');
    }

    /** Done, with its evidence: a photo of the milestone's project, and a note. */
    public function complete(Request $request, MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('update', $checkpoint);

        $projectId = $checkpoint->milestone->project_id;
        $data = $request->validate([
            'photo_id' => [
                $checkpoint->requires_photo ? 'required' : 'nullable',
                'integer',
                Rule::exists(Photo::class, 'id')->where('project_id', $projectId)->whereNull('deleted_at'),
            ],
            'note' => 'nullable|string|max:2000',
        ], [
            'photo_id.required' => 'This checkpoint needs a photo as evidence.',
            'photo_id.exists' => 'Choose a photo of this project.',
        ]);

        $checkpoint->update([
            'photo_id' => $data['photo_id'] ?? null,
            'note' => $data['note'] ?? null,
            'done_at' => now(),
            'done_by' => $request->user()->id,
        ]);

        return redirect()->back()->with('success', 'Checkpoint marked done');
    }

    /** Back to not done; a sign-off goes with it. */
    public function reopen(MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('update', $checkpoint);

        $checkpoint->update(['done_at' => null, 'done_by' => null, 'signed_off_at' => null, 'signed_off_by' => null]);

        return redirect()->back()->with('success', 'Checkpoint reopened');
    }

    public function signOff(Request $request, MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('signOff', $checkpoint);

        if (! $checkpoint->done_at) {
            return redirect()->back()->with('error', 'The team marks a checkpoint done before it can be signed off.');
        }

        $checkpoint->update(['signed_off_at' => now(), 'signed_off_by' => $request->user()->id]);

        return redirect()->back()->with('success', 'Checkpoint signed off');
    }

    public function destroy(MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('delete', $checkpoint);

        $checkpoint->delete();

        return redirect()->back()->with('success', 'Checkpoint removed');
    }
}
