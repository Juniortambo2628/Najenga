<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\MilestoneCheckpoint;
use App\Models\Project;
use App\Models\ProjectTimeline;
use App\Models\ProjectZone;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stage payments (step 1.7): the client releases a milestone's payment once
 * every checkpoint is signed off, and it becomes an expense in its zone.
 * And zones on to-dos (step 1.6).
 */
class StagePaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $editor;
    private Project $project;
    private ProjectZone $zone;
    private ProjectTimeline $milestone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = User::factory()->create(['role' => 'client']);
        $this->editor = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->client->id, 'currency' => 'KES']);
        $this->project->users()->attach($this->editor->id, ['role' => 'editor']);
        $this->zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        $this->milestone = ProjectTimeline::factory()->create([
            'project_id' => $this->project->id,
            'zone_id' => $this->zone->id,
            'title' => 'Kitchen first fix',
            'payment_amount' => 120000,
        ]);
    }

    private function checkpoint(bool $signed): MilestoneCheckpoint
    {
        return MilestoneCheckpoint::create([
            'project_timeline_id' => $this->milestone->id,
            'title' => 'Pipe in place',
            'done_at' => now(),
            'signed_off_at' => $signed ? now() : null,
        ]);
    }

    public function test_client_releases_once_every_checkpoint_is_signed_off(): void
    {
        $this->checkpoint(true);

        $this->actingAs($this->client)
            ->post("/timelines/{$this->milestone->id}/release-payment")
            ->assertSessionHas('success');

        $this->milestone->refresh();
        $this->assertNotNull($this->milestone->payment_released_at);
        $expense = Expense::find($this->milestone->payment_expense_id);
        $this->assertEquals(120000, $expense->amount);
        $this->assertSame($this->zone->id, $expense->zone_id);
        $this->assertSame('Stage payment: Kitchen first fix', $expense->title);
    }

    public function test_not_released_while_a_checkpoint_waits_or_there_are_none(): void
    {
        $this->actingAs($this->client)
            ->post("/timelines/{$this->milestone->id}/release-payment")
            ->assertSessionHas('error');

        $this->checkpoint(true);
        $this->checkpoint(false);

        $this->actingAs($this->client)
            ->post("/timelines/{$this->milestone->id}/release-payment")
            ->assertSessionHas('error', 'Every checkpoint needs signing off first.');

        $this->assertNull($this->milestone->fresh()->payment_released_at);
        $this->assertSame(0, Expense::count());
    }

    public function test_only_the_client_releases_and_only_once(): void
    {
        $this->checkpoint(true);

        $this->actingAs($this->editor)
            ->post("/timelines/{$this->milestone->id}/release-payment")
            ->assertForbidden();

        $this->actingAs($this->client)->post("/timelines/{$this->milestone->id}/release-payment");
        $this->actingAs($this->client)
            ->post("/timelines/{$this->milestone->id}/release-payment")
            ->assertSessionHas('error', 'This payment was already released.');

        $this->assertSame(1, Expense::count());
    }

    public function test_a_released_amount_stays_as_it_was(): void
    {
        $this->checkpoint(true);
        $this->actingAs($this->client)->post("/timelines/{$this->milestone->id}/release-payment");

        $this->actingAs($this->editor)->patch("/timelines/{$this->milestone->id}", [
            'title' => 'Kitchen first fix',
            'start_date' => '2026-12-01',
            'status' => 'completed',
            'payment_amount' => 999,
        ])->assertSessionHasNoErrors();

        $this->assertEquals(120000, $this->milestone->fresh()->payment_amount);
    }

    public function test_milestone_page_says_what_the_payment_waits_on(): void
    {
        $this->checkpoint(false);

        $this->actingAs($this->client)
            ->getJson("/timeline/{$this->milestone->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.timeline.payment.amount', 120000)
            ->assertJsonPath('props.timeline.payment.blocker', 'Every checkpoint needs signing off first.');
    }

    public function test_a_to_do_takes_a_zone_of_its_project(): void
    {
        $elsewhere = ProjectZone::factory()->create();

        $this->actingAs($this->editor)->post('/tasks', [
            'project_id' => $this->project->id,
            'title' => 'Order the sink',
            'zone_id' => $elsewhere->id,
        ])->assertSessionHasErrors('zone_id');

        $this->actingAs($this->editor)->post('/tasks', [
            'project_id' => $this->project->id,
            'title' => 'Order the sink',
            'zone_id' => $this->zone->id,
        ])->assertSessionHasNoErrors();

        $task = Task::where('title', 'Order the sink')->first();
        $this->assertSame($this->zone->id, $task->zone_id);

        $this->actingAs($this->client)
            ->getJson("/zones/{$this->zone->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.tasks.0.title', 'Order the sink')
            ->assertJsonPath('props.zone.counts.open_tasks', 1);
    }
}
