<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\MilestoneCheckpoint;
use App\Models\Photo;
use App\Models\Project;
use App\Models\ProjectTimeline;
use App\Models\ProjectZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Zones: a project's parts (Kitchen, Garden), with their own budget and the
 * records in them (docs/plan-drawings.md, phase 1).
 */
class ZonesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $viewer;
    private User $stranger;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'client']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->stranger = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
    }

    public function test_owner_adds_zones_in_order(): void
    {
        $this->actingAs($this->owner)
            ->post('/zones', ['project_id' => $this->project->id, 'name' => 'Kitchen', 'budget' => 400000])
            ->assertRedirect();
        $this->actingAs($this->owner)
            ->post('/zones', ['project_id' => $this->project->id, 'name' => 'Garden'])
            ->assertRedirect();

        $this->assertSame(['Kitchen', 'Garden'], $this->project->zones()->pluck('name')->all());
        $this->assertEquals(400000, $this->project->zones()->first()->budget);
    }

    public function test_viewer_and_stranger_cannot_add_or_change_zones(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);

        $this->actingAs($this->viewer)
            ->post('/zones', ['project_id' => $this->project->id, 'name' => 'Kitchen'])
            ->assertForbidden();
        $this->actingAs($this->viewer)
            ->patch("/zones/{$zone->id}", ['name' => 'Renamed'])
            ->assertForbidden();
        $this->actingAs($this->stranger)
            ->delete("/zones/{$zone->id}")
            ->assertForbidden();
        $this->actingAs($this->stranger)
            ->get("/zones/{$zone->id}")
            ->assertForbidden();
    }

    public function test_zones_page_lists_each_zones_progress(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id, 'name' => 'Kitchen', 'budget' => 1000]);
        Expense::factory()->create(['project_id' => $this->project->id, 'zone_id' => $zone->id, 'amount' => 250]);
        $milestone = ProjectTimeline::factory()->create(['project_id' => $this->project->id, 'zone_id' => $zone->id, 'status' => 'completed']);
        MilestoneCheckpoint::create(['project_timeline_id' => $milestone->id, 'title' => 'Sink plumbed', 'done_at' => now(), 'signed_off_at' => now()]);
        MilestoneCheckpoint::create(['project_timeline_id' => $milestone->id, 'title' => 'Tiles grouted']);
        ProjectZone::factory()->create(); // another client's

        $this->actingAs($this->viewer)
            ->getJson('/zones', ['X-Kit-Page' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'Zones/Index')
            ->assertJsonCount(1, 'props.zones')
            ->assertJsonPath('props.zones.0.name', 'Kitchen')
            ->assertJsonPath('props.zones.0.spent', 250)
            ->assertJsonPath('props.zones.0.counts.milestones_done', 1)
            ->assertJsonPath('props.zones.0.counts.checkpoints', 2)
            ->assertJsonPath('props.zones.0.counts.checkpoints_signed', 1);
    }

    public function test_zone_page_shows_its_records(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        Expense::factory()->create(['project_id' => $this->project->id, 'zone_id' => $zone->id]);
        Expense::factory()->create(['project_id' => $this->project->id]);

        $this->actingAs($this->viewer)
            ->getJson("/zones/{$zone->id}", ['X-Kit-Page' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'Zones/Show')
            ->assertJsonCount(1, 'props.expenses')
            ->assertJsonPath('props.can.update', false);

        $this->actingAs($this->owner)
            ->getJson("/zones/{$zone->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.can.update', true);
    }

    public function test_a_record_takes_a_zone_of_its_own_project_only(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        $elsewhere = ProjectZone::factory()->create();

        $this->actingAs($this->owner)->post('/timelines', [
            'title' => 'Kitchen first fix',
            'project_id' => $this->project->id,
            'zone_id' => $elsewhere->id,
            'start_date' => '2026-12-01',
            'status' => 'pending',
        ])->assertSessionHasErrors('zone_id');

        $this->actingAs($this->owner)->post('/timelines', [
            'title' => 'Kitchen first fix',
            'project_id' => $this->project->id,
            'zone_id' => $zone->id,
            'start_date' => '2026-12-01',
            'status' => 'pending',
        ])->assertSessionHasNoErrors();

        $this->assertSame($zone->id, ProjectTimeline::where('title', 'Kitchen first fix')->value('zone_id'));
    }

    public function test_expense_form_saves_the_zone(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);

        $this->actingAs($this->owner)->post('/expenses', [
            'title' => 'Cabinets',
            'amount' => 1200,
            'category' => 'materials',
            'project_id' => $this->project->id,
            'zone_id' => $zone->id,
            'expense_date' => '2026-11-30',
        ])->assertSessionHasNoErrors();

        $this->assertSame($zone->id, Expense::where('title', 'Cabinets')->value('zone_id'));
    }

    public function test_moving_a_record_to_another_project_leaves_its_zone(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        $other = Project::factory()->create(['client_id' => $this->owner->id]);
        $photo = Photo::factory()->create(['project_id' => $this->project->id, 'zone_id' => $zone->id]);

        $photo->update(['project_id' => $other->id]);

        $this->assertNull($photo->fresh()->zone_id);
    }

    public function test_deleting_a_zone_keeps_its_records(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        $expense = Expense::factory()->create(['project_id' => $this->project->id, 'zone_id' => $zone->id]);

        $this->actingAs($this->owner)->delete("/zones/{$zone->id}")->assertRedirect(route('zones.index'));

        $this->assertModelMissing($zone);
        $this->assertNull($expense->fresh()->zone_id);
    }

    public function test_adding_a_milestone_from_a_zone_picks_that_zone(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        $elsewhere = ProjectZone::factory()->create();

        $this->actingAs($this->owner)
            ->getJson("/timeline/create?zone={$zone->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.zone.id', $zone->id)
            ->assertJsonPath('props.zone.project_id', $this->project->id);

        $this->actingAs($this->owner)
            ->getJson("/timeline/create?zone={$elsewhere->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.zone', null);
    }
}
