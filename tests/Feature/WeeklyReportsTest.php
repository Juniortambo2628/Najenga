<?php

namespace Tests\Feature;

use App\Jobs\WriteWeeklyReport;
use App\Models\Expense;
use App\Models\FloorPlan;
use App\Models\MilestoneCheckpoint;
use App\Models\PlanPin;
use App\Models\Project;
use App\Models\ProjectTimeline;
use App\Models\ProjectZone;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Notifications\Channels\WhatsAppChannel;
use App\Notifications\WeeklyReportNotification;
use App\Services\Reports\WeeklyFacts;
use App\Services\Reports\WeeklyReportWriter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Weekly reports (step 4.3): the week's facts per zone, Claude's write-up (faked), sent to the team. */
class WeeklyReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $viewer;
    private Project $project;
    private ProjectZone $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00'));
        $this->owner = User::factory()->create(['role' => 'client']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id, 'currency' => 'KES', 'budget' => 1000000]);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
        $this->kitchen = ProjectZone::factory()->create(['project_id' => $this->project->id, 'name' => 'Kitchen']);
    }

    private function seedWeek(): void
    {
        Expense::factory()->create(['project_id' => $this->project->id, 'zone_id' => $this->kitchen->id, 'amount' => 12000, 'title' => 'Tiles', 'expense_date' => '2026-11-24']);
        Expense::factory()->create(['project_id' => $this->project->id, 'zone_id' => $this->kitchen->id, 'amount' => 5000, 'title' => 'Last week', 'expense_date' => '2026-11-20']);
        $m = ProjectTimeline::factory()->create(['project_id' => $this->project->id, 'zone_id' => $this->kitchen->id, 'title' => 'First fix', 'status' => 'in_progress', 'start_date' => '2026-11-10', 'end_date' => '2026-12-04']);
        MilestoneCheckpoint::create(['project_timeline_id' => $m->id, 'title' => 'Waste pipe', 'done_at' => '2026-11-24 09:00', 'signed_off_at' => '2026-11-25 10:00']);
        MilestoneCheckpoint::create(['project_timeline_id' => $m->id, 'title' => 'Sink centred', 'expected_mm' => 1200, 'tolerance_mm' => 10, 'measured_mm' => 1235, 'done_at' => '2026-11-25 09:00']);
        $plan = FloorPlan::create(['project_id' => $this->project->id, 'title' => 'Ground', 'rooms' => []]);
        PlanPin::create(['floor_plan_id' => $plan->id, 'kind' => 'issue', 'x' => 0.2, 'y' => 0.2, 'body' => 'Socket off', 'zone_id' => $this->kitchen->id]);
    }

    public function test_the_facts_count_this_week_only_zone_by_zone(): void
    {
        $this->seedWeek();

        $facts = WeeklyFacts::for($this->project, WeeklyFacts::weekStart());
        $kitchen = collect($facts['zones'])->firstWhere('key', (string) $this->kitchen->id);

        $this->assertSame('2026-11-23', $facts['week']['start']);
        $this->assertEquals(12000, $kitchen['spent']);
        $this->assertSame(['Waste pipe'], $kitchen['checkpoints_signed_off']);
        $this->assertSame(['Waste pipe', 'Sink centred'], $kitchen['checkpoints_done']);
        $this->assertSame(35, $kitchen['out_of_tolerance'][0]['off_mm']);
        $this->assertSame(1, $kitchen['checkpoints_waiting']);
        $this->assertSame(['Socket off'], $kitchen['issues_pinned']);
        $this->assertSame(1, $kitchen['issues_open']);
        $this->assertSame(['First fix'], $kitchen['milestones_next_week']);
        $this->assertEquals(17000, $facts['totals']['spent_to_date']);
        $this->assertNull(collect($facts['zones'])->firstWhere('key', 'none'));
    }

    public function test_without_a_key_the_report_is_the_facts(): void
    {
        config(['services.anthropic.key' => null]);
        $this->seedWeek();

        $this->actingAs($this->owner)->post('/reports', ['project_id' => $this->project->id])->assertRedirect();

        $report = WeeklyReport::first();
        $this->assertSame('facts', $report->status);
        $this->assertSame('2026-11-23', $report->week_start->toDateString());
        $this->assertSame('2026-11-29', $report->week_end->toDateString());
    }

    public function test_writing_a_week_again_replaces_its_report(): void
    {
        config(['services.anthropic.key' => null]);
        // A row as an earlier write or another database may have left it.
        \Illuminate\Support\Facades\DB::table('weekly_reports')->insert(['project_id' => $this->project->id, 'week_start' => '2026-11-23 00:00:00', 'week_end' => '2026-11-29 00:00:00', 'facts' => '{}', 'status' => 'written', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->owner)->post('/reports', ['project_id' => $this->project->id])->assertRedirect();

        $this->assertSame(1, WeeklyReport::count());
        $this->assertSame('facts', WeeklyReport::first()->status);
    }

    public function test_with_a_key_claude_writes_it_up_after_the_response(): void
    {
        config(['services.anthropic.key' => 'sk-test']);
        Bus::fake();

        $this->actingAs($this->owner)->post('/reports', ['project_id' => $this->project->id]);
        $this->actingAs($this->owner)->post('/reports', ['project_id' => $this->project->id]);

        $this->assertSame(1, WeeklyReport::count());
        $this->assertSame('writing', WeeklyReport::first()->status);
        Bus::assertDispatchedAfterResponse(WriteWeeklyReport::class);
    }

    public function test_the_job_keeps_the_write_up_or_why_it_failed(): void
    {
        $this->seedWeek();
        $report = WeeklyReport::create(['project_id' => $this->project->id, 'week_start' => '2026-11-23', 'week_end' => '2026-11-29', 'facts' => WeeklyFacts::for($this->project, WeeklyFacts::weekStart()), 'status' => 'writing']);
        $key = (string) $this->kitchen->id;
        $writer = new class($key) extends WeeklyReportWriter {
            public function __construct(private string $key)
            {
                parent::__construct();
            }

            public function write(array $facts): array
            {
                return ['overall' => 'A busy week in the kitchen.', 'zones' => [$this->key => 'Tiles bought; one checkpoint signed off.']];
            }
        };

        (new WriteWeeklyReport($report))->handle(new \App\Services\Reports\WeeklyReports($writer));

        $report->refresh();
        $this->assertSame('written', $report->status);
        $this->assertSame('A busy week in the kitchen.', $report->summary['overall']);
    }

    public function test_the_prompt_carries_the_facts(): void
    {
        $this->seedWeek();
        $prompt = WeeklyReportWriter::prompt(WeeklyFacts::for($this->project, WeeklyFacts::weekStart()));

        $this->assertStringContainsString('2026-11-23 to 2026-11-29', $prompt);
        $this->assertStringContainsString('"Socket off"', $prompt);
        $this->assertStringContainsString('Money is in KES', $prompt);
    }

    public function test_sending_reaches_everyone_on_the_project(): void
    {
        Notification::fake();
        $report = WeeklyReport::create(['project_id' => $this->project->id, 'week_start' => '2026-11-23', 'week_end' => '2026-11-29', 'facts' => ['zones' => [], 'totals' => []], 'status' => 'facts']);

        $this->actingAs($this->viewer)->post("/reports/{$report->id}/send")->assertForbidden();
        $this->actingAs($this->owner)->post("/reports/{$report->id}/send")->assertSessionHas('success', 'Sent to 2 people');

        Notification::assertSentTo([$this->owner, $this->viewer], WeeklyReportNotification::class);
        $this->assertSame(2, $report->fresh()->sent_to);
    }

    public function test_whatsapp_only_inside_the_24_hour_window(): void
    {
        config(['services.meta.whatsapp_access_token' => 't', 'services.meta.whatsapp_phone_number_id' => '1']);
        $this->owner->forceFill(['whatsapp_verified_at' => now(), 'phone' => '254700000000'])->save();
        $report = WeeklyReport::create(['project_id' => $this->project->id, 'week_start' => '2026-11-23', 'week_end' => '2026-11-29', 'facts' => ['zones' => []], 'status' => 'facts']);
        $notification = new WeeklyReportNotification($report);

        $this->assertNotContains(WhatsAppChannel::class, $notification->via($this->owner->fresh()));
        $this->assertNull($notification->toWhatsApp($this->owner)['params']);
    }

    public function test_members_read_reports_and_strangers_cannot(): void
    {
        $report = WeeklyReport::create(['project_id' => $this->project->id, 'week_start' => '2026-11-23', 'week_end' => '2026-11-29', 'facts' => ['zones' => [], 'totals' => []], 'status' => 'facts']);
        $stranger = User::factory()->create(['role' => 'client']);

        $this->actingAs($this->viewer)->getJson("/reports/{$report->id}", ['X-Kit-Page' => 'true'])
            ->assertOk()->assertJsonPath('props.can.update', false)->assertJsonPath('props.recipients', 2);
        $this->actingAs($this->viewer)->post('/reports', ['project_id' => $this->project->id])->assertForbidden();
        $this->actingAs($stranger)->get("/reports/{$report->id}")->assertForbidden();
        $this->actingAs($stranger)->getJson('/reports', ['X-Kit-Page' => 'true'])->assertJsonCount(0, 'props.reports');
    }

    public function test_only_owners_turn_the_monday_report_on(): void
    {
        $this->actingAs($this->viewer)->patch("/projects/{$this->project->id}/weekly-reports", ['auto' => true])->assertForbidden();
        $this->actingAs($this->owner)->patch("/projects/{$this->project->id}/weekly-reports", ['auto' => true])->assertSessionHas('success');

        $this->assertTrue($this->project->fresh()->weekly_report_auto);
        $this->actingAs($this->owner)->getJson('/reports', ['X-Kit-Page' => 'true'])->assertJsonPath('props.automatic', [$this->project->id]);
    }

    public function test_monday_sends_last_weeks_report_for_projects_that_asked_once(): void
    {
        config(['services.anthropic.key' => null]);
        Notification::fake();
        $this->project->update(['weekly_report_auto' => true]);
        $other = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 06:47:00'));

        $this->artisan('reports:send-weekly')->assertSuccessful();
        $this->artisan('reports:send-weekly')->assertSuccessful();

        $reports = WeeklyReport::where('project_id', $this->project->id)->get();
        $this->assertCount(1, $reports);
        $this->assertSame('2026-11-23', $reports[0]->week_start->toDateString());
        $this->assertNotNull($reports[0]->sent_at);
        $this->assertSame(0, WeeklyReport::where('project_id', $other->id)->count());
        Notification::assertSentToTimes($this->owner, WeeklyReportNotification::class, 1);
    }

    public function test_with_a_report_template_whatsapp_reaches_people_outside_the_window(): void
    {
        config(['services.meta.whatsapp_access_token' => 't', 'services.meta.whatsapp_phone_number_id' => '1', 'services.meta.whatsapp_report_template' => 'weekly_report']);
        $this->owner->forceFill(['whatsapp_verified_at' => now(), 'phone' => '254700000000'])->save();
        $report = WeeklyReport::create(['project_id' => $this->project->id, 'week_start' => '2026-11-23', 'week_end' => '2026-11-29', 'facts' => ['zones' => []], 'summary' => ['overall' => "A busy week.\nTiles bought.", 'zones' => []], 'status' => 'written']);
        $notification = new WeeklyReportNotification($report);

        $this->assertContains(WhatsAppChannel::class, $notification->via($this->owner->fresh()));
        $message = $notification->toWhatsApp($this->owner);
        $this->assertSame('weekly_report', $message['template']);
        $this->assertSame('A busy week. Tiles bought.', $message['params'][1]);
        $this->assertCount(3, $message['params']);
    }
}
