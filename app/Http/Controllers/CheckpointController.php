<?php

namespace App\Http\Controllers;

use App\Jobs\CheckCheckpointPhoto;
use App\Models\MilestoneCheckpoint;
use App\Models\Photo;
use App\Models\ProjectTimeline;
use App\Services\Checkpoints\CheckpointPhotoChecker;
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

        $data = $request->validate(self::rules());

        $timeline->checkpoints()->create([
            ...self::measurement($data),
            'requires_photo' => $request->boolean('requires_photo'),
            'position' => (int) $timeline->checkpoints()->max('position') + 1,
        ]);

        return redirect()->back()->with('success', 'Checkpoint added');
    }

    public function update(Request $request, MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('update', $checkpoint);

        $data = $request->validate(self::rules());

        $checkpoint->update([...self::measurement($data), 'requires_photo' => $request->boolean('requires_photo')]);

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
            'measured_mm' => [$checkpoint->expected_mm !== null ? 'required' : 'nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'measured_mm.required' => 'Enter what you measured, in mm.',
            'photo_id.required' => 'This checkpoint needs a photo as evidence.',
            'photo_id.exists' => 'Choose a photo of this project.',
        ]);

        $checkpoint->update([
            'photo_id' => $data['photo_id'] ?? null,
            'note' => $data['note'] ?? null,
            'measured_mm' => $data['measured_mm'] ?? null,
            'done_at' => now(),
            // A new photo or measurement needs checking again.
            'photo_check_status' => 'idle',
            'photo_check_verdict' => null,
            'photo_check_note' => null,
            'photo_checked_at' => null,
            'done_by' => $request->user()->id,
        ]);

        return redirect()->back()->with(
            $checkpoint->outOfTolerance() ? 'error' : 'success',
            $checkpoint->outOfTolerance()
                ? sprintf('Marked done, but %d mm off the drawing (allowed %d mm). The client is asked to accept it before signing off.', abs($checkpoint->deviationMm()), $checkpoint->tolerance_mm ?? MilestoneCheckpoint::DEFAULT_TOLERANCE_MM)
                : 'Checkpoint marked done',
        );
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

        if ($checkpoint->outOfTolerance() && ! $request->boolean('accept_deviation')) {
            return redirect()->back()->with('error', 'This checkpoint was measured outside its tolerance: confirm you accept it to sign it off.');
        }

        $checkpoint->update(['signed_off_at' => now(), 'signed_off_by' => $request->user()->id]);

        return redirect()->back()->with('success', 'Checkpoint signed off');
    }

    /** Claude checks the photo, after the response; the page follows photo_check_status. */
    public function checkPhoto(Request $request, MilestoneCheckpoint $checkpoint, CheckpointPhotoChecker $checker)
    {
        abort_unless($request->user()->can('update', $checkpoint) || $request->user()->can('signOff', $checkpoint), 403);

        if (! $checker->available()) {
            return redirect()->back()->with('error', 'Checking photos needs an Anthropic API key on the server.');
        }
        if (! $checkpoint->photo_id) {
            return redirect()->back()->with('error', 'This checkpoint has no photo to check.');
        }

        $checkpoint->update(['photo_check_status' => 'checking', 'photo_check_note' => null, 'photo_check_verdict' => null]);
        CheckCheckpointPhoto::dispatch($checkpoint)->afterResponse();

        return redirect()->back()->with('success', 'Claude is looking at the photo.');
    }

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        return [
            'title' => 'required|string|max:191',
            'requires_photo' => 'boolean',
            'expected_mm' => 'nullable|integer|min:0|max:1000000',
            'tolerance_mm' => 'nullable|integer|min:0|max:100000',
        ];
    }

    /** The checkpoint's fields, with the default tolerance when a measurement is asked for without one. */
    private static function measurement(array $data): array
    {
        $expected = $data['expected_mm'] ?? null;

        return [
            'title' => $data['title'],
            'expected_mm' => $expected,
            'tolerance_mm' => $expected !== null ? ($data['tolerance_mm'] ?? MilestoneCheckpoint::DEFAULT_TOLERANCE_MM) : null,
        ];
    }

    public function destroy(MilestoneCheckpoint $checkpoint)
    {
        $this->authorize('delete', $checkpoint);

        $checkpoint->delete();

        return redirect()->back()->with('success', 'Checkpoint removed');
    }
}
