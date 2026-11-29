<?php

namespace App\Http\Controllers;

use App\Jobs\SyncTaskToGoogle;
use App\Models\FloorPlan;
use App\Models\Photo;
use App\Models\PlanPin;
use App\Models\Task;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Pins on a floor plan (docs/plan-drawings.md, step 2.4): an issue opens a
 * to-do in the room's zone; a photo pin shows where a photo was taken; a note
 * is a note. Owners and editors pin; members see them.
 */
class PlanPinController extends Controller
{
    public function store(Request $request, FloorPlan $floorPlan)
    {
        $this->authorize('update', $floorPlan);

        $data = $request->validate([
            'kind' => ['required', Rule::in(PlanPin::KINDS)],
            'x' => 'required|numeric|between:0,1',
            'y' => 'required|numeric|between:0,1',
            'body' => 'nullable|string|max:2000|required_unless:kind,photo',
            'photo_id' => [
                'nullable', 'integer', 'required_if:kind,photo',
                Rule::exists(Photo::class, 'id')->where('project_id', $floorPlan->project_id)->whereNull('deleted_at'),
            ],
        ], [
            'body.required_unless' => 'Say what it is.',
            'photo_id.required_if' => 'Choose the photo.',
            'photo_id.exists' => 'Choose a photo of this project.',
        ]);

        $room = $floorPlan->roomAt((float) $data['x'], (float) $data['y']);
        $pin = new PlanPin([
            ...$data,
            'floor_plan_id' => $floorPlan->id,
            'user_id' => $request->user()->id,
            'photo_id' => $data['kind'] === 'photo' ? $data['photo_id'] : null,
            'room_key' => $room['key'] ?? null,
            'zone_id' => $room['zone_id'] ?? null,
        ]);
        $pin->save();

        if ($pin->kind === 'issue') {
            $task = Task::create([
                'project_id' => $floorPlan->project_id,
                'zone_id' => $pin->zone_id,
                'user_id' => $request->user()->id,
                'title' => Str::limit(Str::squish($pin->body), 180, '…'),
                'notes' => sprintf('Pinned on the plan "%s"%s.', $floorPlan->title, $room ? " in {$room['name']}" : '')
                    .(mb_strlen(Str::squish($pin->body)) > 180 ? "\n\n".$pin->body : ''),
                'priority' => 'normal',
                'status' => 'open',
                'source' => 'plan',
                'sourceable_type' => PlanPin::class,
                'sourceable_id' => $pin->id,
            ]);
            $pin->update(['task_id' => $task->id]);
            SyncTaskToGoogle::forTask($task);
            ActivityLogger::log('task.created', sprintf('Pinned the issue "%s" on a floor plan', $task->title), $task);
        }

        return redirect()->back()->with('success', match ($pin->kind) {
            'issue' => 'Issue pinned. It is on the to-do list too.',
            'photo' => 'Photo pinned',
            default => 'Note pinned',
        });
    }

    /** Resolve it, or open it again; an issue's to-do follows. */
    public function update(Request $request, PlanPin $planPin)
    {
        $this->authorize('update', $planPin->plan);

        $data = $request->validate(['resolved' => 'required|boolean']);
        $resolved = (bool) $data['resolved'];

        $planPin->update(['resolved_at' => $resolved ? now() : null]);
        if ($planPin->kind === 'issue' && $planPin->task) {
            $planPin->task->update([
                'status' => $resolved ? 'done' : 'open',
                'completed_at' => $resolved ? now() : null,
                'completed_by' => $resolved ? $request->user()->id : null,
            ]);
            SyncTaskToGoogle::forTask($planPin->task);
        }

        return redirect()->back()->with('success', $resolved ? 'Marked resolved' : 'Opened again');
    }

    /** The pin goes; an issue's to-do stays on the list. */
    public function destroy(PlanPin $planPin)
    {
        $this->authorize('update', $planPin->plan);

        $planPin->delete();

        return redirect()->back()->with('success', 'Pin removed');
    }
}
