<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\WhatsAppLog;
use App\Notifications\Channels\WhatsAppChannel;
use App\Notifications\ReminderNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppRemindersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.display_timezone' => 'Africa/Nairobi',
            'services.meta.whatsapp_access_token' => 'token',
            'services.meta.whatsapp_phone_number_id' => '12345',
            'services.meta.whatsapp_reminder_template' => null,
        ]);
        $this->user = User::factory()->create(['role' => 'client', 'whatsapp_wa_id' => '254712345678', 'whatsapp_verified_at' => now()]);
        $this->project = Project::factory()->create(['client_id' => $this->user->id]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function flightTomorrow(): CalendarEvent
    {
        CarbonImmutable::setTestNow('2026-12-30 15:05:00');
        $event = CalendarEvent::create([
            'project_id' => $this->project->id, 'user_id' => $this->user->id, 'kind' => 'flight',
            'title' => 'Flight KQ 610', 'location' => 'JKIA', 'starts_at' => CarbonImmutable::parse('2026-12-31 15:00', 'UTC'),
        ]);
        $event->attendees()->attach($this->user->id, ['response' => 'accepted']);

        return $event;
    }

    private function wroteRecently(): void
    {
        WhatsAppLog::create(['user_id' => $this->user->id, 'phone_number' => '+254712345678', 'message' => 'hi', 'direction' => 'inbound', 'status' => 'received', 'timestamp' => now()->subHours(3)]);
    }

    public function test_inside_the_24_hours_a_plain_message_goes(): void
    {
        $this->flightTomorrow();
        $this->wroteRecently();

        $this->artisan('reminders:send')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r['type'] === 'text'
            && $r['to'] === '+254712345678'
            && str_contains($r['text']['body'], 'Flight tomorrow: Flight KQ 610')
            && str_contains($r['text']['body'], 'JKIA'));
    }

    public function test_outside_the_window_the_approved_template_goes(): void
    {
        config(['services.meta.whatsapp_reminder_template' => 'najenga_reminder']);
        $this->flightTomorrow();

        $this->artisan('reminders:send');

        Http::assertSent(fn (Request $r) => $r['type'] === 'template'
            && $r['template']['name'] === 'najenga_reminder'
            && $r['template']['language']['code'] === 'en'
            && $r['template']['components'][0]['parameters'][0]['text'] === 'Flight KQ 610'
            && str_starts_with($r['template']['components'][0]['parameters'][1]['text'], 'Tomorrow, Thursday 31 December 2026, 18:00'));
    }

    public function test_outside_the_window_with_no_template_only_the_email_goes(): void
    {
        $this->flightTomorrow();
        // Counted as sent whatever the mail transport is (CI uses the log mailer).
        $emails = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function () use (&$emails) {
            $emails++;
        });

        $this->artisan('reminders:send');

        Http::assertNothingSent();
        // The reminder still went (by email), once.
        $this->assertSame(1, \App\Models\ReminderSent::count());
        $this->assertSame(1, $emails);
    }

    public function test_a_timed_to_do_by_whatsapp(): void
    {
        CarbonImmutable::setTestNow('2026-12-03 10:31:00');
        $this->wroteRecently();
        Task::create(['project_id' => $this->project->id, 'user_id' => $this->user->id, 'title' => 'Book the crane', 'due_on' => '2026-12-03', 'due_time' => '14:30', 'status' => 'open']);

        $this->artisan('reminders:send');

        Http::assertSent(fn (Request $r) => str_contains($r['text']['body'], 'Due in 1 hour: Book the crane'));
    }

    public function test_who_gets_whatsapp_reminders(): void
    {
        $this->assertContains(WhatsAppChannel::class, ReminderNotification::channelsFor($this->user));

        // Turned off in Settings.
        $this->user->forceFill(['preferences' => ['whatsapp_reminders' => false]])->save();
        $this->assertNotContains(WhatsAppChannel::class, ReminderNotification::channelsFor($this->user->fresh()));

        // Number not verified.
        $unverified = User::factory()->create(['whatsapp_wa_id' => '254700000000', 'whatsapp_verified_at' => null]);
        $this->assertNotContains(WhatsAppChannel::class, ReminderNotification::channelsFor($unverified));

        // WhatsApp not set up on the server.
        config(['services.meta.whatsapp_access_token' => null]);
        $this->assertNotContains(WhatsAppChannel::class, ReminderNotification::channelsFor($this->user));
    }

    public function test_someone_with_only_whatsapp_still_gets_reminded(): void
    {
        $this->user->forceFill(['preferences' => ['email_reminders' => false]])->save();
        $this->flightTomorrow();
        $this->wroteRecently();

        $this->artisan('reminders:send');

        Http::assertSentCount(1);
    }
}
