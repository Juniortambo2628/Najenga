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

    public function test_a_measurement_outside_its_tolerance_needs_accepting_to_sign_off(): void
    {
        $this->actingAs($this->editor)->post("/timelines/{$this->milestone->id}/checkpoints", ['title' => 'Waste pipe from the corner', 'expected_mm' => 450])
            ->assertSessionHasNoErrors();
        $checkpoint = $this->milestone->checkpoints()->first();
        $this->assertSame(\App\Models\MilestoneCheckpoint::DEFAULT_TOLERANCE_MM, $checkpoint->tolerance_mm);

        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", [])->assertSessionHasErrors('measured_mm');
        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", ['measured_mm' => 472])->assertSessionHas('error');

        $checkpoint->refresh();
        $this->assertSame(22, $checkpoint->deviationMm());
        $this->assertTrue($checkpoint->outOfTolerance());

        $this->actingAs($this->client)->post("/checkpoints/{$checkpoint->id}/sign-off")->assertSessionHas('error');
        $this->assertNull($checkpoint->fresh()->signed_off_at);
        $this->actingAs($this->client)->post("/checkpoints/{$checkpoint->id}/sign-off", ['accept_deviation' => true])->assertSessionHas('success');
        $this->assertNotNull($checkpoint->fresh()->signed_off_at);
    }

    public function test_a_measurement_within_tolerance_signs_off_as_usual(): void
    {
        $checkpoint = $this->checkpoint(['expected_mm' => 450, 'tolerance_mm' => 10]);

        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", ['measured_mm' => 455])->assertSessionHas('success');
        $this->assertFalse($checkpoint->fresh()->outOfTolerance());
        $this->actingAs($this->client)->post("/checkpoints/{$checkpoint->id}/sign-off")->assertSessionHas('success');
    }

    public function test_checking_a_photo_runs_after_the_response_and_keeps_claudes_answer(): void
    {
        config(['services.anthropic.key' => 'sk-test']);
        \Illuminate\Support\Facades\Bus::fake();
        $photo = Photo::factory()->create(['project_id' => $this->project->id]);
        $checkpoint = $this->checkpoint(['photo_id' => $photo->id, 'done_at' => now()]);

        $this->actingAs($this->viewer)->post("/checkpoints/{$checkpoint->id}/check-photo")->assertForbidden();
        $this->actingAs($this->client)->post("/checkpoints/{$checkpoint->id}/check-photo")->assertSessionHas('success');
        $this->assertSame('checking', $checkpoint->fresh()->photo_check_status);
        \Illuminate\Support\Facades\Bus::assertDispatchedAfterResponse(\App\Jobs\CheckCheckpointPhoto::class);
    }

    public function test_without_a_key_or_a_photo_there_is_nothing_to_check(): void
    {
        config(['services.anthropic.key' => null]);
        $checkpoint = $this->checkpoint();
        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/check-photo")->assertSessionHas('error');

        config(['services.anthropic.key' => 'sk-test']);
        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/check-photo")->assertSessionHas('error', 'This checkpoint has no photo to check.');
    }

    public function test_the_job_keeps_the_verdict_or_why_it_failed(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $photo = Photo::factory()->create(['project_id' => $this->project->id]);
        $photo->addMedia(\Illuminate\Http\UploadedFile::fake()->image('pipe.jpg', 800, 600))->toMediaCollection('photos', 'public');
        $checkpoint = $this->checkpoint(['photo_id' => $photo->id, 'expected_mm' => 450, 'measured_mm' => 452, 'photo_check_status' => 'checking']);

        $checker = new class extends \App\Services\Checkpoints\CheckpointPhotoChecker {
            public array $seen = [];

            public function check(\App\Models\MilestoneCheckpoint $checkpoint, string $image, string $mediaType): array
            {
                $this->seen = [$mediaType, strlen($image) > 0];

                return ['verdict' => 'doubt', 'note' => 'Only two sockets are visible; the checkpoint asks for three.'];
            }
        };
        (new \App\Jobs\CheckCheckpointPhoto($checkpoint))->handle($checker);

        $checkpoint->refresh();
        $this->assertSame('checked', $checkpoint->photo_check_status);
        $this->assertSame('doubt', $checkpoint->photo_check_verdict);
        $this->assertStringStartsWith('image/', $checker->seen[0]);

        $failing = new class extends \App\Services\Checkpoints\CheckpointPhotoChecker {
            public function check(\App\Models\MilestoneCheckpoint $checkpoint, string $image, string $mediaType): array
            {
                throw new \RuntimeException('Claude is busy right now. Try again in a minute.');
            }
        };
        (new \App\Jobs\CheckCheckpointPhoto($checkpoint))->handle($failing);
        $this->assertSame('failed', $checkpoint->fresh()->photo_check_status);
    }

    public function test_the_prompt_carries_the_checkpoint_and_its_measurement(): void
    {
        $checkpoint = $this->checkpoint(['title' => 'Three sockets on the island', 'expected_mm' => 450, 'tolerance_mm' => 5, 'measured_mm' => 452]);
        $prompt = \App\Services\Checkpoints\CheckpointPhotoChecker::prompt($checkpoint);

        $this->assertStringContainsString('"Three sockets on the island"', $prompt);
        $this->assertStringContainsString('450 mm (within 5 mm)', $prompt);
        $this->assertStringContainsString('measured 452 mm', $prompt);
    }

    public function test_marking_done_again_clears_the_old_photo_check(): void
    {
        $photo = Photo::factory()->create(['project_id' => $this->project->id]);
        $checkpoint = $this->checkpoint(['photo_check_status' => 'checked', 'photo_check_verdict' => 'looks_right', 'photo_check_note' => 'Fine']);

        $this->actingAs($this->editor)->post("/checkpoints/{$checkpoint->id}/complete", ['photo_id' => $photo->id]);

        $this->assertSame('idle', $checkpoint->fresh()->photo_check_status);
        $this->assertNull($checkpoint->fresh()->photo_check_verdict);
    }
}
