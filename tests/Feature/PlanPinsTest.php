<?php

namespace Tests\Feature;

use App\Models\FloorPlan;
use App\Models\Photo;
use App\Models\PlanPin;
use App\Models\Project;
use App\Models\ProjectZone;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins on a floor plan (step 2.4): an issue opens a to-do in the room's zone,
 * a photo pin points at a project photo, a note is a note.
 */
class PlanPinsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $viewer;
    private Project $project;
    private ProjectZone $kitchen;
    private FloorPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'client']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
        $this->kitchen = ProjectZone::factory()->create(['project_id' => $this->project->id, 'name' => 'Kitchen']);
        $this->plan = FloorPlan::create([
            'project_id' => $this->project->id,
            'title' => 'Ground floor',
            'rooms' => [['key' => 'k', 'name' => 'Kitchen', 'zone_id' => $this->kitchen->id, 'area_m2' => null, 'outline' => [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.1, 0.5]]]],
        ]);
    }

    public function test_an_issue_pin_opens_a_to_do_in_the_rooms_zone(): void
    {
        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", [
            'kind' => 'issue', 'x' => 0.3, 'y' => 0.3, 'body' => 'Socket 20 cm off the drawing',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $pin = PlanPin::first();
        $this->assertSame('k', $pin->room_key);
        $this->assertSame($this->kitchen->id, $pin->zone_id);
        $task = Task::find($pin->task_id);
        $this->assertSame('Socket 20 cm off the drawing', $task->title);
        $this->assertSame($this->kitchen->id, $task->zone_id);
        $this->assertSame('plan', $task->source);
        $this->assertStringContainsString('in Kitchen', $task->notes);
    }

    public function test_a_pin_outside_every_room_has_no_zone(): void
    {
        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", [
            'kind' => 'note', 'x' => 0.8, 'y' => 0.8, 'body' => 'Septic tank here',
        ])->assertSessionHasNoErrors();

        $this->assertNull(PlanPin::first()->zone_id);
        $this->assertSame(0, Task::count());
    }

    public function test_a_photo_pin_needs_a_photo_of_this_project(): void
    {
        $other = Photo::factory()->create();
        $photo = Photo::factory()->create(['project_id' => $this->project->id]);

        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", ['kind' => 'photo', 'x' => 0.2, 'y' => 0.2])
            ->assertSessionHasErrors('photo_id');
        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", ['kind' => 'photo', 'x' => 0.2, 'y' => 0.2, 'photo_id' => $other->id])
            ->assertSessionHasErrors('photo_id');
        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", ['kind' => 'photo', 'x' => 0.2, 'y' => 0.2, 'photo_id' => $photo->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($photo->id, PlanPin::first()->photo_id);
    }

    public function test_viewers_see_pins_but_cannot_add_or_change_them(): void
    {
        $pin = PlanPin::create(['floor_plan_id' => $this->plan->id, 'kind' => 'note', 'x' => 0.2, 'y' => 0.2, 'body' => 'Note']);

        $this->actingAs($this->viewer)->post("/floor-plans/{$this->plan->id}/pins", ['kind' => 'note', 'x' => 0.2, 'y' => 0.2, 'body' => 'x'])->assertForbidden();
        $this->actingAs($this->viewer)->patch("/plan-pins/{$pin->id}", ['resolved' => true])->assertForbidden();
        $this->actingAs($this->viewer)->delete("/plan-pins/{$pin->id}")->assertForbidden();

        $this->actingAs($this->viewer)
            ->getJson("/floor-plans/{$this->plan->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonCount(1, 'props.plan.pins')
            ->assertJsonPath('props.photos', []);
    }

    public function test_resolving_an_issue_ticks_off_its_to_do_and_back(): void
    {
        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", ['kind' => 'issue', 'x' => 0.3, 'y' => 0.3, 'body' => 'Crack in screed']);
        $pin = PlanPin::first();

        $this->actingAs($this->owner)->patch("/plan-pins/{$pin->id}", ['resolved' => true])->assertRedirect();
        $this->assertSame('done', $pin->task->fresh()->status);
        $this->assertTrue($pin->fresh()->isResolved());

        $this->actingAs($this->owner)->patch("/plan-pins/{$pin->id}", ['resolved' => false]);
        $this->assertSame('open', $pin->task->fresh()->status);
    }

    public function test_removing_a_pin_keeps_its_to_do(): void
    {
        $this->actingAs($this->owner)->post("/floor-plans/{$this->plan->id}/pins", ['kind' => 'issue', 'x' => 0.3, 'y' => 0.3, 'body' => 'Crack']);
        $pin = PlanPin::first();

        $this->actingAs($this->owner)->delete("/plan-pins/{$pin->id}")->assertRedirect();

        $this->assertModelMissing($pin);
        $this->assertSame(1, Task::count());
    }

    public function test_the_zone_page_lists_its_pins(): void
    {
        PlanPin::create(['floor_plan_id' => $this->plan->id, 'kind' => 'note', 'x' => 0.2, 'y' => 0.2, 'body' => 'Tiles chosen', 'zone_id' => $this->kitchen->id, 'room_key' => 'k']);

        $this->actingAs($this->viewer)
            ->getJson("/zones/{$this->kitchen->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.pins.0.body', 'Tiles chosen')
            ->assertJsonPath('props.pins.0.floor_plan_id', $this->plan->id);
    }

    public function test_a_point_is_found_in_its_room(): void
    {
        $outline = [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.1, 0.5]];
        $this->assertTrue(FloorPlan::inside(0.3, 0.3, $outline));
        $this->assertFalse(FloorPlan::inside(0.6, 0.3, $outline));
        $this->assertSame('k', $this->plan->roomAt(0.2, 0.4)['key']);
        $this->assertNull($this->plan->roomAt(0.9, 0.9));
    }
}
