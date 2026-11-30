<?php

namespace Tests\Feature;

use App\Jobs\ReadFloorPlan;
use App\Models\FloorPlan;
use App\Models\Project;
use App\Models\ProjectZone;
use App\Models\User;
use App\Services\FloorPlans\FloorPlanReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Floor plans (phase 2): a plan as an image, its rooms read by Claude (faked
 * here) or drawn by hand, each room one of the project's zones.
 */
class FloorPlansTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $viewer;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->owner = User::factory()->create(['role' => 'client']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
    }

    private function plan(array $attributes = []): FloorPlan
    {
        $plan = FloorPlan::create(['project_id' => $this->project->id, 'title' => 'Ground floor', 'rooms' => [], ...$attributes]);
        $plan->addMedia(UploadedFile::fake()->image('plan.png', 800, 600))->toMediaCollection('plan', 'public');

        return $plan;
    }

    private function square(float $x, float $y, float $size = 0.2): array
    {
        return [[$x, $y], [$x + $size, $y], [$x + $size, $y + $size], [$x, $y + $size]];
    }

    public function test_owner_adds_a_plan_and_viewer_cannot(): void
    {
        $this->actingAs($this->owner)->post('/floor-plans', [
            'project_id' => $this->project->id,
            'title' => 'Ground floor',
            'image' => UploadedFile::fake()->image('plan.png', 1600, 1200),
            'width' => 1600,
            'height' => 1200,
        ])->assertRedirect();

        $plan = FloorPlan::first();
        $this->assertSame('Ground floor', $plan->title);
        $this->assertNotNull($plan->image_url);

        $this->actingAs($this->viewer)->post('/floor-plans', [
            'project_id' => $this->project->id,
            'title' => 'Sneaky',
            'image' => UploadedFile::fake()->image('plan.png'),
        ])->assertForbidden();
    }

    public function test_rooms_are_saved_with_zones_of_the_project_only(): void
    {
        $plan = $this->plan();
        $kitchen = ProjectZone::factory()->create(['project_id' => $this->project->id, 'name' => 'Kitchen']);
        $elsewhere = ProjectZone::factory()->create();

        $this->actingAs($this->owner)->patch("/floor-plans/{$plan->id}", [
            'rooms' => [['name' => 'Kitchen', 'zone_id' => $elsewhere->id, 'outline' => $this->square(0.1, 0.1)]],
        ])->assertSessionHasErrors('rooms.0.zone_id');

        $this->actingAs($this->owner)->patch("/floor-plans/{$plan->id}", [
            'rooms' => [
                ['name' => 'Kitchen', 'zone_id' => $kitchen->id, 'outline' => $this->square(0.1, 0.1)],
                ['name' => 'Garden', 'zone_id' => null, 'outline' => $this->square(0.5, 0.5)],
            ],
            'create_zones' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $rooms = $plan->fresh()->roomList();
        $this->assertSame($kitchen->id, $rooms[0]['zone_id']);
        $garden = ProjectZone::where('project_id', $this->project->id)->where('name', 'Garden')->first();
        $this->assertNotNull($garden);
        $this->assertSame($garden->id, $rooms[1]['zone_id']);
        $this->assertNotEmpty($rooms[1]['key']);
    }

    public function test_an_outline_needs_three_corners_inside_the_image(): void
    {
        $plan = $this->plan();

        $this->actingAs($this->owner)->patch("/floor-plans/{$plan->id}", [
            'rooms' => [['name' => 'Bad', 'outline' => [[0.1, 0.1], [1.5, 0.2], [0.3, 0.3]]]],
        ])->assertSessionHasErrors('rooms.0.outline.1.0');

        $this->actingAs($this->viewer)->patch("/floor-plans/{$plan->id}", ['title' => 'x'])->assertForbidden();
    }

    public function test_reading_without_a_key_says_so(): void
    {
        config(['services.anthropic.key' => null]);
        $plan = $this->plan();

        $this->actingAs($this->owner)->post("/floor-plans/{$plan->id}/read")->assertSessionHas('error');
        $this->assertSame('idle', $plan->fresh()->read_status);
    }

    public function test_reading_starts_after_the_response(): void
    {
        config(['services.anthropic.key' => 'sk-test']);
        Bus::fake();
        $plan = $this->plan();

        $this->actingAs($this->owner)->post("/floor-plans/{$plan->id}/read")->assertSessionHas('success');

        $this->assertSame('reading', $plan->fresh()->read_status);
        Bus::assertDispatchedAfterResponse(ReadFloorPlan::class);
    }

    public function test_the_job_keeps_what_claude_read_and_matches_zones_by_name(): void
    {
        $plan = $this->plan(['read_status' => 'reading']);
        $kitchen = ProjectZone::factory()->create(['project_id' => $this->project->id, 'name' => 'Kitchen']);
        $reader = new class extends FloorPlanReader {
            public function readPlan(string $image, string $mediaType): array
            {
                return [
                    'rooms' => [
                        ['name' => 'kitchen', 'area_m2' => 12.5, 'outline' => [[0.1, 0.1], [0.4, 0.1], [0.4, 0.4]]],
                        ['name' => 'Bed 2', 'area_m2' => null, 'outline' => [[0.5, 0.1], [0.8, 0.1], [0.8, 0.4]]],
                    ],
                    'openings' => [['kind' => 'door', 'at' => [0.25, 0.1], 'width_m' => 0.9]],
                ];
            }
        };

        (new ReadFloorPlan($plan))->handle($reader);

        $plan->refresh();
        $this->assertSame('read', $plan->read_status);
        $this->assertSame($kitchen->id, $plan->roomList()[0]['zone_id']);
        $this->assertNull($plan->roomList()[1]['zone_id']);
        $this->assertSame('door', $plan->openingList()[0]['kind']);
        $this->assertNotEmpty($plan->openingList()[0]['key']);
    }

    public function test_a_failed_read_is_kept_for_the_page(): void
    {
        $plan = $this->plan(['read_status' => 'reading']);
        $reader = new class extends FloorPlanReader {
            public function readPlan(string $image, string $mediaType): array
            {
                throw new \RuntimeException('Claude is busy right now. Try again in a minute.');
            }
        };

        (new ReadFloorPlan($plan))->handle($reader);

        $this->assertSame('failed', $plan->fresh()->read_status);
        $this->assertSame('Claude is busy right now. Try again in a minute.', $plan->fresh()->read_error);
    }

    public function test_what_claude_returns_is_cleaned(): void
    {
        $rooms = FloorPlanReader::clean([
            ['name' => ' Kitchen ', 'area_m2' => '12.5', 'outline' => [['x' => -0.1, 'y' => 0.1], ['x' => 0.4, 'y' => 1.2], ['x' => 0.4, 'y' => 0.4]]],
            ['name' => 'Two corners', 'area_m2' => null, 'outline' => [['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1]]],
            ['name' => '', 'area_m2' => null, 'outline' => [['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1], ['x' => 0, 'y' => 1]]],
        ]);

        $this->assertCount(1, $rooms);
        $this->assertSame('Kitchen', $rooms[0]['name']);
        $this->assertSame(12.5, $rooms[0]['area_m2']);
        $this->assertSame([[0.0, 0.1], [0.4, 1.0], [0.4, 0.4]], $rooms[0]['outline']);
    }

    public function test_doors_windows_and_the_floor_are_saved(): void
    {
        $plan = $this->plan();

        $this->actingAs($this->owner)->patch(route('floor-plans.update', $plan), [
            'openings' => [['kind' => 'gate', 'at' => [0.2, 0.2]]],
        ])->assertSessionHasErrors('openings.0.kind');

        $this->actingAs($this->owner)->patch(route('floor-plans.update', $plan), [
            'level' => 1,
            'openings' => [
                ['kind' => 'door', 'at' => [0.2, 0.123456], 'width_m' => 0.9],
                ['key' => 'w1', 'kind' => 'window', 'at' => [0.5, 0.1]],
            ],
        ])->assertSessionHasNoErrors();

        $plan->refresh();
        $this->assertSame(1, $plan->level);
        $this->assertSame([0.2, 0.1235], $plan->openingList()[0]['at']);
        $this->assertNotEmpty($plan->openingList()[0]['key']);
        $this->assertSame('w1', $plan->openingList()[1]['key']);
        $this->assertNull($plan->openingList()[1]['width_m']);
    }

    public function test_rooms_keep_the_order_they_were_sent_in(): void
    {
        $plan = $this->plan();

        $this->actingAs($this->owner)->patch(route('floor-plans.update', $plan), [
            'rooms' => [
                ['name' => 'New room', 'outline' => $this->square(0.1, 0.1)],
                ['key' => 'old', 'name' => 'Old room', 'outline' => $this->square(0.5, 0.5)],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['New room', 'Old room'], array_column($plan->fresh()->roomList(), 'name'));
    }

    public function test_what_claude_says_of_doors_and_windows_is_cleaned(): void
    {
        $openings = FloorPlanReader::cleanOpenings([
            ['kind' => 'door', 'x' => 1.4, 'y' => 0.5, 'width_m' => 0.9],
            ['kind' => 'window', 'x' => 0.3, 'y' => 0.2, 'width_m' => 40],
            ['kind' => 'stairs', 'x' => 0.3, 'y' => 0.2, 'width_m' => null],
        ]);

        $this->assertSame([
            ['kind' => 'door', 'at' => [1.0, 0.5], 'width_m' => 0.9],
            ['kind' => 'window', 'at' => [0.3, 0.2], 'width_m' => null],
        ], $openings);
    }

    public function test_the_3d_view_carries_the_projects_other_floors(): void
    {
        $ground = $this->plan(['title' => 'Ground floor']);
        $this->plan(['title' => 'First floor', 'level' => 1]);
        FloorPlan::create(['project_id' => Project::factory()->create()->id, 'title' => 'Elsewhere', 'rooms' => []]);

        $this->actingAs($this->owner)->getJson("/floor-plans/{$ground->id}/3d", ['X-Kit-Page' => 'true'])
            ->assertOk()
            ->assertJsonCount(1, 'props.floors')
            ->assertJsonPath('props.floors.0.title', 'First floor')
            ->assertJsonPath('props.floors.0.level', 1)
            ->assertJsonPath('props.plan.level', 0);
    }

    public function test_zones_page_carries_the_plans(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id]);
        $this->plan(['rooms' => [['key' => 'a', 'name' => 'Kitchen', 'zone_id' => $zone->id, 'area_m2' => null, 'outline' => $this->square(0.1, 0.1)]]]);

        $this->actingAs($this->viewer)
            ->getJson('/zones', ['X-Kit-Page' => 'true'])
            ->assertJsonCount(1, 'props.plans')
            ->assertJsonPath('props.plans.0.rooms.0.zone_id', $zone->id);

        $this->actingAs($this->viewer)
            ->getJson("/zones/{$zone->id}", ['X-Kit-Page' => 'true'])
            ->assertJsonPath('props.plan.title', 'Ground floor');
    }

    public function test_the_3d_view_carries_each_zones_sign_off_dates(): void
    {
        $zone = ProjectZone::factory()->create(['project_id' => $this->project->id, 'name' => 'Kitchen']);
        $plan = $this->plan(['rooms' => [['key' => 'a', 'name' => 'Kitchen', 'zone_id' => $zone->id, 'area_m2' => 16, 'outline' => $this->square(0.1, 0.1)]]]);
        $milestone = \App\Models\ProjectTimeline::factory()->create(['project_id' => $this->project->id, 'zone_id' => $zone->id, 'start_date' => '2026-06-01', 'end_date' => '2026-07-01', 'status' => 'in_progress']);
        \App\Models\MilestoneCheckpoint::create(['project_timeline_id' => $milestone->id, 'title' => 'Pipe', 'done_at' => '2026-06-10', 'signed_off_at' => '2026-06-12 10:00:00']);
        \App\Models\MilestoneCheckpoint::create(['project_timeline_id' => $milestone->id, 'title' => 'Tiles']);

        $this->actingAs($this->viewer)
            ->getJson("/floor-plans/{$plan->id}/3d", ['X-Kit-Page' => 'true'])
            ->assertOk()
            ->assertJsonPath('component', 'FloorPlans/View3d')
            ->assertJsonPath('props.zones.0.name', 'Kitchen')
            ->assertJsonPath('props.zones.0.checkpoints', ['2026-06-12', null])
            ->assertJsonPath('props.zones.0.milestones.0.end_date', '2026-07-01')
            ->assertJsonPath('props.range.start', min('2026-06-01', $this->project->start_date?->format('Y-m-d') ?? '2026-06-01'));

        $stranger = User::factory()->create(['role' => 'client']);
        $this->actingAs($stranger)->get("/floor-plans/{$plan->id}/3d")->assertForbidden();
    }
}
