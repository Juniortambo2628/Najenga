<?php

namespace App\Http\Controllers;

use App\Http\Page;
use App\Http\Requests\StoreTaskRequest;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskSuggestion;
use App\Jobs\SyncTaskToGoogle;
use App\Notifications\TaskAssignedNotification;
use App\Services\ActivityLogger;
use App\Services\Mentions;
use App\Traits\HasProjectScope;
use App\Traits\RespondsWithModel;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The shared to-do list: every project's to-dos in one place, the
 * suggestions found in uploads, and ticking them off together.
 */
class TaskController extends Controller
{
    use HasProjectScope, RespondsWithModel;

    public function index(Request $request)
    {
        $user = $request->user();
        $projects = $this->getClientProjects();

        $tasks = Task::visibleTo($user)
            ->with(['assignee:id,first_name,last_name', 'creator:id,first_name,last_name', 'completer:id,first_name,last_name', 'project:id,name,client_id', 'zone:id,name'])
            ->withCount('comments')
            // Open first, soonest due first, undated after dated.
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByRaw('CASE WHEN due_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_on')
            ->orderBy('due_time')
            ->orderByDesc('completed_at')
            ->get()
            ->map(fn (Task $task) => $this->present($task, $user));

        $members = Project::whereIn('id', $projects->pluck('id'))->with(['users:id,first_name,last_name', 'client:id,first_name,last_name'])->get()
            ->mapWithKeys(fn (Project $project) => [$project->id => $project->members()->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])->values()]);

        $suggestions = TaskSuggestion::waitingFor($user)
            ->with('project:id,name')
            ->orderByRaw('CASE WHEN due_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_on')
            ->get();

        return Page::render('Tasks/Index', [
            'tasks' => $tasks,
            'projects' => $projects,
            'members' => $members,
            'zones' => $this->getEditableZones(),
            'suggestions' => $suggestions,
            'today' => now(config('app.display_timezone'))->toDateString(),
            'openTaskId' => $request->integer('task') ?: null,
        ]);
    }

    public function store(StoreTaskRequest $request)
    {
        $project = Project::findOrFail($request->integer('project_id'));
        abort_unless($project->userCanEdit($request->user()), 403, "You can't add to-dos to this project.");
        $this->assertMember($project, $request->input('assignee_id'));

        $task = Task::create([
            ...$request->safe()->only(['title', 'notes', 'due_on', 'due_time', 'assignee_id', 'zone_id']),
            'priority' => $request->input('priority', 'normal'),
            'status' => 'open',
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
        ]);

        $this->afterSave($task, null, null);
        SyncTaskToGoogle::forTask($task);
        ActivityLogger::log('task.created', sprintf('Added the to-do "%s"', $task->title), $task);

        return $this->respondOrRedirect($request, 'To-do added', response()->json(['task' => $task], 201));
    }

    public function update(StoreTaskRequest $request, Task $task)
    {
        $this->authorize('update', $task);
        $this->assertMember($task->project, $request->input('assignee_id'));

        $previousAssignee = $task->assignee_id;
        $previousOwner = $task->calendarOwnerId();
        $previousNotes = $task->notes;
        $task->update($request->safe()->only(['title', 'notes', 'due_on', 'due_time', 'assignee_id', 'priority', 'zone_id']));

        $this->afterSave($task, $previousAssignee, $previousNotes);
        SyncTaskToGoogle::forTask($task, $previousOwner);

        return $this->respondOrRedirect($request, 'To-do saved', response()->json(['task' => $task]));
    }

    /** Tick it off, or open it again. */
    public function toggle(Request $request, Task $task)
    {
        $this->authorize('complete', $task);

        $done = ! $task->isDone();
        $task->update([
            'status' => $done ? 'done' : 'open',
            'completed_at' => $done ? now() : null,
            'completed_by' => $done ? $request->user()->id : null,
        ]);

        if ($done) {
            ActivityLogger::log('task.completed', sprintf('Ticked off "%s"', $task->title), $task);
        }
        SyncTaskToGoogle::forTask($task);

        return $this->respondOrRedirect($request, $done ? 'Done' : 'Opened again', response()->json(['task' => $task]));
    }

    public function destroy(Request $request, Task $task)
    {
        $this->authorize('delete', $task);
        SyncTaskToGoogle::removeAll($task);
        $task->delete();
        ActivityLogger::log('task.deleted', sprintf('Deleted the to-do "%s"', $task->title));

        return $this->respondOrRedirect($request, 'To-do deleted');
    }

    /** Tell a new assignee, and anyone newly mentioned in the notes. */
    private function afterSave(Task $task, ?int $previousAssignee, ?string $previousNotes): void
    {
        $user = request()->user();
        $task->loadMissing('project');

        if ($task->assignee_id && (int) $task->assignee_id !== (int) $previousAssignee && (int) $task->assignee_id !== (int) $user->id) {
            $task->assignee?->notify(new TaskAssignedNotification($task, $user));
        }

        Mentions::notify($task->notes, $task->project, $user, sprintf('the to-do "%s"', $task->title), route('tasks.index', ['task' => $task->id], false), $previousNotes);
    }

    /** Only someone on the project can be given one of its to-dos. */
    private function assertMember(Project $project, mixed $userId): void
    {
        if ($userId && ! $project->members()->contains('id', (int) $userId)) {
            throw ValidationException::withMessages(['assignee_id' => 'They are not on this project.']);
        }
    }

    /** @return array<string, mixed> */
    private function present(Task $task, $user): array
    {
        return [
            ...$task->only(['id', 'project_id', 'title', 'notes', 'due_time', 'priority', 'status', 'source', 'assignee_id', 'user_id', 'comments_count', 'zone_id']),
            'zone_name' => $task->zone?->name,
            'due_on' => $task->due_on?->toDateString(),
            'due_time' => $task->due_time ? substr($task->due_time, 0, 5) : null,
            'completed_at' => $task->completed_at?->toIso8601String(),
            'project_name' => $task->project?->name,
            'assignee_name' => $task->assignee?->name,
            'creator_name' => $task->creator?->name,
            'completer_name' => $task->completer?->name,
            'assigned_to_me' => (int) $task->assignee_id === (int) $user->id,
            'can' => [
                'update' => $user->can('update', $task),
                'complete' => $user->can('complete', $task),
            ],
        ];
    }
}
