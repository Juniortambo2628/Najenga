<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Document;
use App\Models\Photo;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The comments box shows each author as `user.name`, so every comments
 * response has to carry it — not just first_name/last_name.
 */
class CommentAuthorNameTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['role' => 'client', 'first_name' => 'Wanjiru', 'last_name' => 'Kamau']);
        $this->project = Project::factory()->create(['client_id' => $this->user->id]);
    }

    public static function commentables(): array
    {
        return [
            'photo' => ['photo', Photo::class],
            'document' => ['document', Document::class],
            'to-do' => ['task', Task::class],
        ];
    }

    private function makeResource(string $class)
    {
        if ($class === Task::class) {
            return Task::create(['project_id' => $this->project->id, 'user_id' => $this->user->id, 'title' => 'Order cement']);
        }

        return $class::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->project->id]);
    }

    #[DataProvider('commentables')]
    public function test_listed_comments_and_replies_carry_the_authors_name(string $type, string $class): void
    {
        $resource = $this->makeResource($class);
        $parent = Comment::factory()->create([
            'commentable_type' => $class,
            'commentable_id' => $resource->id,
            'user_id' => $this->user->id,
        ]);
        Comment::factory()->create([
            'commentable_type' => $class,
            'commentable_id' => $resource->id,
            'user_id' => $this->user->id,
            'parent_id' => $parent->id,
        ]);

        $this->actingAs($this->user)
            ->getJson("/comments?commentable_id={$resource->id}&commentable_type={$type}")
            ->assertOk()
            ->assertJsonPath('0.user.name', 'Wanjiru Kamau')
            ->assertJsonPath('0.replies.0.user.name', 'Wanjiru Kamau')
            ->assertJsonMissingPath('0.replies.0.user.phone');
    }

    #[DataProvider('commentables')]
    public function test_a_new_comment_and_an_edit_carry_the_authors_name(string $type, string $class): void
    {
        $resource = $this->makeResource($class);

        $id = $this->actingAs($this->user)
            ->postJson('/comments', [
                'commentable_type' => $type,
                'commentable_id' => $resource->id,
                'body' => 'Looks good',
            ])
            ->assertCreated()
            ->assertJsonPath('user.name', 'Wanjiru Kamau')
            ->json('id');

        $this->actingAs($this->user)
            ->patchJson("/comments/{$id}", ['body' => 'Looks great'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Wanjiru Kamau');
    }
}
