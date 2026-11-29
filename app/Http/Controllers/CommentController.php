<?php

namespace App\Http\Controllers;

use App\Http\Requests\CommentQueryRequest;
use App\Http\Requests\StoreCommentRequest;
use App\Http\Requests\UpdateCommentRequest;
use App\Models\Comment;
use App\Models\Project;
use App\Traits\HasPolymorphicType;
use App\Traits\DispatchesActivityNotifications;
use Illuminate\Support\Facades\Auth;

class CommentController extends Controller
{
    use HasPolymorphicType, DispatchesActivityNotifications;

    /**
     * The comments box shows each author as `user.name`. That's an accessor on
     * User, not a column, so it's appended here — for top-level comments, their
     * replies, and what store/update send back.
     */
    private function withAuthorNames(Comment $comment): Comment
    {
        $comment->user?->append('name');

        if ($comment->relationLoaded('replies')) {
            $comment->replies->each(fn (Comment $reply) => $this->withAuthorNames($reply));
        }

        return $comment;
    }

    public function index(CommentQueryRequest $request)
    {
        $modelClass = $this->getModelClass($request->commentable_type);

        if (!$modelClass) {
            return response()->json(['error' => 'Invalid resource type'], 400);
        }

        $resource = $modelClass::find($request->commentable_id);
        if ($resource) {
            $this->authorize('view', $resource);
        }

        $comments = Comment::where('commentable_id', $request->commentable_id)
            ->where('commentable_type', $modelClass)
            ->whereNull('parent_id')
            ->with([Comment::AUTHOR, 'replies'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->each(fn (Comment $comment) => $this->withAuthorNames($comment));

        return response()->json($comments);
    }

    public function store(StoreCommentRequest $request)
    {
        $modelClass = $this->getModelClass($request->commentable_type);

        if (!$modelClass) {
            return response()->json(['error' => 'Invalid resource type'], 400);
        }

        $resource = $modelClass::findOrFail($request->commentable_id);

        // The parent id comes straight from the request, so without this any
        // signed-in user could post a comment onto someone else's photo,
        // document or project.
        $this->authorize('view', $resource);

        $comment = $resource->comments()->create([
            'body' => $request->body,
            'user_id' => Auth::id(),
            'parent_id' => $request->parent_id,
        ]);

        // Notify other project users
        $project = $resource instanceof \App\Models\Project ? $resource : $resource->project;
        if ($project) {
            $this->notifyProjectMembers(
                $project,
                Auth::user()->name,
                $request->parent_id ? 'New Reply' : 'New Comment',
                Auth::user()->name . ($request->parent_id ? ' replied to a comment on ' : ' commented on ') . $request->commentable_type
            );
        }

        if ($project) {
            \App\Services\Mentions::notify(
                $comment->body,
                $project,
                Auth::user(),
                sprintf('a comment on the %s "%s"', $request->commentable_type, $resource->title ?? $resource->name ?? ''),
                $this->linkTo($resource),
            );
        }

        return response()->json($this->withAuthorNames($comment->load(Comment::AUTHOR)), 201);
    }

    public function update(UpdateCommentRequest $request, Comment $comment)
    {
        $this->authorize('update', $comment);

        $before = $comment->body;
        $comment->update([
            'body' => $request->body,
        ]);

        $resource = $comment->commentable;
        $project = $resource instanceof Project ? $resource : $resource?->project;
        \App\Services\Mentions::notify($comment->body, $project, Auth::user(), 'a comment', $resource ? $this->linkTo($resource) : '/', $before);

        return response()->json($this->withAuthorNames($comment->load(Comment::AUTHOR)));
    }

    public function destroy(Comment $comment)
    {
        $this->authorize('delete', $comment);

        $comment->delete();

        return response()->json(['message' => 'Comment deleted']);
    }

    /** Where a mention notification sends people: the thing commented on. */
    private function linkTo(object $resource): string
    {
        return match (true) {
            $resource instanceof Project => route('projects.show', $resource->id, false),
            $resource instanceof \App\Models\Photo => route('photos.show', $resource->id, false),
            $resource instanceof \App\Models\Document => route('documents.show', $resource->id, false),
            $resource instanceof \App\Models\Task => route('tasks.index', ['task' => $resource->id], false),
            default => '/',
        };
    }
}
