<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskSuggestion;
use App\Services\ActivityLogger;
use App\Traits\RespondsWithModel;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What to do with a to-do found in an upload: add it (to the list, or to the
 * calendar when it is a meeting or a flight), or dismiss it.
 */
class TaskSuggestionController extends Controller
{
    use RespondsWithModel;

    public function accept(Request $request, TaskSuggestion $suggestion)
    {
        $this->authorizeSuggestion($request, $suggestion);

        $data = $request->validate([
            'project_id' => [$suggestion->project_id ? 'nullable' : 'required', 'integer', 'exists:projects,id'],
            'title' => ['sometimes', 'required', 'string', 'max:191'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'assignee_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'as' => ['sometimes', Rule::in(['task', 'event'])],
        ]);

        $project = Project::findOrFail($data['project_id'] ?? $suggestion->project_id);
        abort_unless($project->userCanEdit($request->user()), 403, "You can't add to this project.");

        $fields = [
            'title' => $data['title'] ?? $suggestion->title,
            'due_on' => array_key_exists('due_on', $data) ? $data['due_on'] : $suggestion->due_on?->toDateString(),
            'due_time' => array_key_exists('due_time', $data) ? $data['due_time'] : ($suggestion->due_time ? substr($suggestion->due_time, 0, 5) : null),
        ];

        $added = ($data['as'] ?? ($suggestion->as_event ? 'event' : 'task')) === 'event' && $fields['due_on']
            ? app(\App\Services\Calendar\EventFromSuggestion::class)->create($suggestion, $project, $fields, $request->user())
            : $this->createTask($suggestion, $project, $fields, $data['assignee_id'] ?? null, $request);

        $suggestion->update([
            'status' => 'accepted',
            'project_id' => $project->id,
            'task_id' => $added instanceof Task ? $added->id : null,
        ]);

        return $this->respondOrRedirect($request, $added instanceof Task ? 'Added to the to-do list' : 'Added to the calendar', response()->json(['added' => $added]));
    }

    public function dismiss(Request $request, TaskSuggestion $suggestion)
    {
        $this->authorizeSuggestion($request, $suggestion);
        $suggestion->update(['status' => 'dismissed']);

        return $this->respondOrRedirect($request, 'Suggestion dismissed');
    }

    private function createTask(TaskSuggestion $suggestion, Project $project, array $fields, ?int $assigneeId, Request $request): Task
    {
        if ($assigneeId && ! $project->members()->contains('id', $assigneeId)) {
            $assigneeId = null;
        }

        $task = Task::create([
            ...$fields,
            'notes' => $suggestion->notes,
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'assignee_id' => $assigneeId,
            'source' => $suggestion->kind,
            'sourceable_type' => $suggestion->sourceable_type,
            'sourceable_id' => $suggestion->sourceable_id,
        ]);
        ActivityLogger::log('task.created', sprintf('Added the suggested to-do "%s"', $task->title), $task);
        \App\Jobs\SyncTaskToGoogle::forTask($task);

        return $task;
    }

    /** The person it was found for, or an editor on its project. */
    private function authorizeSuggestion(Request $request, TaskSuggestion $suggestion): void
    {
        abort_unless($suggestion->status === 'pending', 409, 'This suggestion was already dealt with.');

        $user = $request->user();
        abort_unless(
            (int) $suggestion->user_id === (int) $user->id || ($suggestion->project && $suggestion->project->userCanEdit($user)),
            403,
        );
    }
}
