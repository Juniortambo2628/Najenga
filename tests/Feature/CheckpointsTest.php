<?php

namespace Tests\Feature;

use App\Models\MilestoneCheckpoint;
use App\Models\Photo;
use App\Models\Project;
use App\Models\ProjectTimeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A milestone's checkpoints: the team marks them done, with a photo where one
 * is asked for; only the project's client signs them off (step 1.4).
 */
class CheckpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $editor;
    private User $viewer;
    private Project $project;
    private ProjectTimeline $milestone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = User::factory()->create(['role' => 'client']);
        $this->editor = User::factory()->create(['role' => 'client']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->client->id]);
        $this->project->users()->attach($this->editor->id, ['role' => 'editor']);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
        $this->milestone = ProjectTimeline::factory()->create(['project_id' => $this->project->id]);
    }

    private function checkpoint(array $attributes = []): MilestoneCheckpoint
    {
        return MilestoneCheckpoint::create(['project_timeline_id' => $this->milestone->id, 'title' => 'Waste pipe at 450 mm', ...$attributes]);
    }

    public function test_editor_adds_a_checkpoint_and_viewer_cannot(): void
    {
        $this->actingAs($this->editor)
            ->post("/timelines/{$this->milestone->id}/checkpoints", ['title' => 'Waste pipe at 450 mm', 'requires_photo' => true])
            ->assertRedirect();
        $this->actingAs($this->viewer)
            ->post("/timelines/{$this->milestone->id}/checkpoints", ['title' => 'Sneaky'])
            ->assertForbidden();

        $this->assertSame(1, $this->milestone->checkpoints()->count());
        $this->assertTrue($this->milestone->checkpoints()->first()->requires_photo);
    }

    public function test_a_checkpoint_asking_for_a_photo_needs_one_of_this_project(): void
    {
        $checkpoint = $this->checkpoint(['requires_photo' => true]);
        $otherPhoto = Photo::factory()->create();
        $photo = Photo::factory()->create(['project_id' => $this->project->id]);

        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", [])
            ->assertSessionHasErrors('photo_id');
        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", ['photo_id' => $otherPhoto->id])
            ->assertSessionHasErrors('photo_id');
        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", ['photo_id' => $photo->id, 'note' => 'Measured'])
            ->assertSessionHasNoErrors();

        $checkpoint->refresh();
        $this->assertSame('done', $checkpoint->state());
        $this->assertSame($photo->id, $checkpoint->photo_id);
        $this->assertSame($this->editor->id, $checkpoint->done_by);
    }

    public function test_only_the_client_signs_off_and_only_once_done(): void
    {
        $checkpoint = $this->checkpoint();

        $this->actingAs($this->client)->post("/checkpoints/{$checkpoint->id}/sign-off")
            ->assertSessionHas('error');
        $this->assertNull($checkpoint->fresh()->signed_off_at);

        $checkpoint->update(['done_at' => now(), 'done_by' => $this->editor->id]);

        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/sign-off")->assertForbidden();
        $this->actingAs($this->client)->post("/checkpoints/{$checkpoint->id}/sign-off")->assertSessionHas('success');

        $this->assertSame('signed_off', $checkpoint->fresh()->state());
    }

    public function test_reopening_clears_the_sign_off(): void
    {
        $checkpoint = $this->checkpoint(['done_at' => now(), 'signed_off_at' => now(), 'signed_off_by' => $this->client->id]);

        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/reopen")->assertRedirect();

        $this->assertSame('pending', $checkpoint->fresh()->state());
    }

    public function test_milestone_page_carries_its_checkpoints_and_who_may_sign(): void
    {
        $this->checkpoint();

        $this->actingAs($this->client)
            ->getJson("/timeline/{$this->milestone->id}", ['X-Kit-Page' => 'true'])
            ->assertOk()
            ->assertJsonCount(1, 'props.checkpoints')
            ->assertJsonPath('props.checkpoints.0.state', 'pending')
            ->assertJsonPath('props.can.sign_off', true);

        $this->actingAs($this->editor)
            ->getJson("/timeline/{$this->milestone->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.can.sign_off', false)
            ->assertJsonPath('props.can.update', true);
    }

    public function test_editor_removes_a_checkpoint_and_viewer_cannot(): void
    {
        $checkpoint = $this->checkpoint();

        $this->actingAs($this->viewer)->delete("/checkpoints/{$checkpoint->id}")->assertForbidden();
        $this->actingAs($this->editor)->delete("/checkpoints/{$checkpoint->id}")->assertRedirect();

        $this->assertModelMissing($checkpoint);
    }
}
