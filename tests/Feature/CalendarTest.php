<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Project;
use App\Models\ReminderSent;
use App\Models\Task;
use App\Models\TaskSuggestion;
use App\Models\User;
use App\Notifications\DailyDigestNotification;
use App\Notifications\EventInvitationNotification;
use App\Notifications\ReminderNotification;
use App\Services\Calendar\Ics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $editor;
    private User $viewer;
    private User $stranger;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.display_timezone' => 'Africa/Nairobi']);
        $this->owner = User::factory()->create(['role' => 'client', 'first_name' => 'Olive', 'last_name' => 'Owner']);
        $this->editor = User::factory()->create(['role' => 'client']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->stranger = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->editor->id, ['role' => 'editor']);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function meeting(array $overrides = []): array
    {
        return $overrides + [
            'project_id' => $this->project->id,
            'title' => 'Meeting with the team',
            'starts_on' => '2026-12-10',
            'starts_time' => '10:00',
            'ends_time' => '11:30',
            'location' => 'Karen site',
            'attendee_ids' => [$this->editor->id, $this->viewer->id],
        ];
    }

    public function test_scheduling_a_meeting_invites_the_team_by_email_with_a_calendar_file(): void
    {
        Notification::fake();

        $this->actingAs($this->owner)->post('/events', $this->meeting())->assertRedirect()->assertSessionHasNoErrors();

        $event = CalendarEvent::sole();
        // 10:00 in Nairobi is 07:00 UTC.
        $this->assertSame('2026-12-10 07:00:00', $event->starts_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-10 08:30:00', $event->ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('accepted', $event->attendees->firstWhere('id', $this->owner->id)->pivot->response);
        $this->assertSame('pending', $event->attendees->firstWhere('id', $this->editor->id)->pivot->response);

        Notification::assertSentTo($this->editor, EventInvitationNotification::class, function ($n) {
            $mail = $n->toMail($this->editor);

            return $n->type === 'invite'
                && str_contains($mail->subject, 'Invitation: Meeting with the team')
                && $mail->rawAttachments[0]['name'] === 'invite.ics'
                && str_contains($mail->rawAttachments[0]['data'], 'DTSTART:20261210T070000Z')
                && str_contains($mail->actionUrl, 'signature=');
        });
        Notification::assertNotSentTo($this->owner, EventInvitationNotification::class);
    }

    public function test_only_people_on_the_project_are_invited_and_only_editors_schedule(): void
    {
        $this->actingAs($this->owner)->post('/events', $this->meeting(['attendee_ids' => [$this->stranger->id]]))->assertSessionHasErrors('attendee_ids');
        $this->actingAs($this->viewer)->post('/events', $this->meeting())->assertForbidden();
    }

    public function test_a_start_time_or_all_day_is_needed_and_the_end_comes_after(): void
    {
        $this->actingAs($this->owner)->post('/events', $this->meeting(['starts_time' => null]))->assertSessionHasErrors('starts_time');
        $this->actingAs($this->owner)->post('/events', $this->meeting(['ends_time' => '09:00']))->assertSessionHasErrors('ends_time');
        $this->actingAs($this->owner)->post('/events', $this->meeting(['starts_time' => null, 'ends_time' => null, 'all_day' => true]))->assertSessionHasNoErrors();
        $this->assertTrue(CalendarEvent::sole()->all_day);
    }

    public function test_moving_a_meeting_sends_changed_invites_and_asks_again(): void
    {
        $this->actingAs($this->owner)->post('/events', $this->meeting());
        $event = CalendarEvent::sole();
        $this->actingAs($this->editor)->post("/events/{$event->id}/respond", ['response' => 'accepted']);
        Notification::fake();

        $this->actingAs($this->owner)->patch("/events/{$event->id}", $this->meeting(['project_id' => null, 'starts_time' => '14:00', 'ends_time' => '15:00']) + [])
            ->assertSessionHasErrors('project_id');

        $payload = $this->meeting();
        unset($payload['project_id']);
        $this->actingAs($this->owner)->patch("/events/{$event->id}", ['starts_time' => '14:00', 'ends_time' => '15:00'] + $payload)->assertSessionHasNoErrors();

        Notification::assertSentTo($this->editor, EventInvitationNotification::class, fn ($n) => $n->type === 'update');
        $event->refresh();
        $this->assertSame(1, $event->sequence);
        $this->assertSame('pending', $event->attendees()->where('users.id', $this->editor->id)->first()->pivot->response);
    }

    public function test_taking_someone_off_tells_them_and_cancelling_tells_everyone(): void
    {
        $this->actingAs($this->owner)->post('/events', $this->meeting());
        $event = CalendarEvent::sole();
        Notification::fake();

        $payload = $this->meeting(['attendee_ids' => [$this->editor->id]]);
        unset($payload['project_id']);
        $this->actingAs($this->owner)->patch("/events/{$event->id}", $payload);
        Notification::assertSentTo($this->viewer, EventInvitationNotification::class, fn ($n) => $n->type === 'cancel');
        Notification::assertNotSentTo($this->editor, EventInvitationNotification::class);
        $this->assertFalse($event->attendees()->where('users.id', $this->viewer->id)->exists());

        $this->actingAs($this->viewer)->delete("/events/{$event->id}")->assertForbidden();
        $this->actingAs($this->editor)->delete("/events/{$event->id}")->assertRedirect();
        // Whoever cancels it isn't told; the organizer is.
        Notification::assertSentTo($this->owner, EventInvitationNotification::class, fn ($n) => $n->type === 'cancel');
        Notification::assertNotSentTo($this->editor, EventInvitationNotification::class);
        $this->assertSame(0, CalendarEvent::count());
    }

    public function test_answering_from_the_calendar_and_from_the_email_link(): void
    {
        // The email link expires a day after the meeting ends, so answer before then.
        CarbonImmutable::setTestNow('2026-12-09 09:00:00');

        $this->actingAs($this->owner)->post('/events', $this->meeting());
        $event = CalendarEvent::sole();

        $this->actingAs($this->viewer)->post("/events/{$event->id}/respond", ['response' => 'tentative'])->assertRedirect();
        $this->assertSame('tentative', $event->attendees()->where('users.id', $this->viewer->id)->first()->pivot->response);

        $this->actingAs($this->stranger)->post("/events/{$event->id}/respond", ['response' => 'accepted'])->assertForbidden();

        auth()->logout();
        $link = EventInvitationNotification::responseUrl($event, $this->editor, 'declined');
        $this->get($link)->assertRedirect(route('calendar.index', ['date' => '2026-12-10']));
        $this->assertSame('declined', $event->attendees()->where('users.id', $this->editor->id)->first()->pivot->response);

        // A link changed by hand is refused.
        $this->get(str_replace('declined', 'accepted', $link))->assertForbidden();
    }

    public function test_the_calendar_shows_the_months_events_to_dos_and_phases(): void
    {
        $this->actingAs($this->owner)->post('/events', $this->meeting());
        Task::create(['project_id' => $this->project->id, 'title' => 'Pay the mason', 'due_on' => '2026-12-12', 'status' => 'open']);
        Task::create(['project_id' => $this->project->id, 'title' => 'Next year', 'due_on' => '2027-03-01', 'status' => 'open']);
        $this->project->timelines()->create(['title' => 'Roofing', 'start_date' => '2026-11-20', 'end_date' => '2026-12-05', 'status' => 'in_progress']);

        $this->actingAs($this->viewer)->get('/calendar?date=2026-12')
            ->assertOk()
            ->assertPage(fn ($page) => $page->component('Calendar/Index')
                ->where('month', '2026-12')
                ->where('range.from', '2026-11-30')
                ->where('events.0.title', 'Meeting with the team')
                ->where('events.0.start_time', '10:00')
                ->where('events.0.my_response', 'pending')
                ->where('events.0.can_update', false)
                ->has('tasks', 1)
                ->where('phases.0.title', 'Roofing'));

        $this->actingAs($this->stranger)->get('/calendar?date=2026-12')->assertPage(fn ($page) => $page->has('events', 0));
        // The project's owner (its client) may change it, though another editor scheduled it.
        CalendarEvent::query()->update(['user_id' => $this->editor->id]);
        $this->actingAs($this->owner)->get('/calendar?date=2026-12')->assertPage(fn ($page) => $page->where('events.0.can_update', true));
    }

    public function test_the_add_to_calendar_file(): void
    {
        $this->actingAs($this->owner)->post('/events', $this->meeting(['title' => 'Site visit; with, the engineer']));
        $event = CalendarEvent::sole();

        $ics = $this->actingAs($this->viewer)->get("/events/{$event->id}/ics")->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')->getContent();
        $this->assertStringContainsString("SUMMARY:Site visit\\; with\\, the engineer\r\n", $ics);
        $this->assertStringContainsString('UID:' . $event->uid, $ics);
        $this->assertStringContainsString('TRIGGER:-PT60M', $ics);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }

        $this->actingAs($this->stranger)->get("/events/{$event->id}/ics")->assertForbidden();
    }

    public function test_a_suggested_flight_goes_on_the_calendar(): void
    {
        Notification::fake();
        $suggestion = TaskSuggestion::create([
            'user_id' => $this->editor->id, 'project_id' => $this->project->id, 'kind' => 'flight', 'as_event' => true,
            'title' => 'Flight KQ 610 NBO → MBA', 'due_on' => '2026-12-31', 'due_time' => '18:00', 'location' => 'NBO', 'fingerprint' => 'f',
        ]);

        $this->actingAs($this->editor)->post("/task-suggestions/{$suggestion->id}/accept")->assertRedirect();

        $event = CalendarEvent::sole();
        $this->assertSame('flight', $event->kind);
        $this->assertSame('2026-12-31 15:00', $event->starts_at->utc()->format('Y-m-d H:i'));
        $this->assertSame([1440, 180], $event->reminderMinutes());
        $this->assertSame(0, Task::count());
        $this->assertSame('accepted', $suggestion->fresh()->status);
    }

    public function test_reminders_go_once_at_the_right_time_and_not_to_people_who_declined(): void
    {
        Notification::fake();
        $event = CalendarEvent::create([
            'project_id' => $this->project->id, 'user_id' => $this->owner->id, 'kind' => 'flight', 'title' => 'Flight KQ 610',
            'starts_at' => CarbonImmutable::parse('2026-12-31 15:00', 'UTC'),
        ]);
        $event->attendees()->attach([$this->owner->id => ['response' => 'accepted'], $this->editor->id => ['response' => 'declined'], $this->viewer->id => ['response' => 'pending']]);
        $this->viewer->forceFill(['preferences' => ['email_reminders' => false]])->save();

        CarbonImmutable::setTestNow('2026-12-30 14:00:00'); // 25 hours before: nothing yet
        $this->artisan('reminders:send')->assertSuccessful();
        Notification::assertNothingSent();

        CarbonImmutable::setTestNow('2026-12-30 15:05:00'); // the day-before reminder
        $this->artisan('reminders:send');
        $this->artisan('reminders:send');
        Notification::assertSentToTimes($this->owner, ReminderNotification::class, 1);
        Notification::assertNotSentTo($this->editor, ReminderNotification::class);
        Notification::assertNotSentTo($this->viewer, ReminderNotification::class);

        CarbonImmutable::setTestNow('2026-12-31 12:01:00'); // three hours before
        $this->artisan('reminders:send');
        Notification::assertSentToTimes($this->owner, ReminderNotification::class, 2);
        Notification::assertSentTo($this->owner, ReminderNotification::class, fn ($n) => $n->minutesBefore === 180
            && str_starts_with($n->toMail($this->owner)->subject, 'Flight in 3 hours'));

        $this->assertSame(2, ReminderSent::count());
    }

    public function test_a_timed_to_do_reminds_its_assignee_an_hour_before(): void
    {
        Notification::fake();
        // 14:30 in Nairobi is 11:30 UTC.
        $task = Task::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'assignee_id' => $this->editor->id, 'title' => 'Book the crane', 'due_on' => '2026-12-03', 'due_time' => '14:30', 'status' => 'open']);

        CarbonImmutable::setTestNow('2026-12-03 10:31:00');
        $this->artisan('reminders:send');

        Notification::assertSentTo($this->editor, ReminderNotification::class, fn ($n) => $n->item->is($task));
        Notification::assertNotSentTo($this->owner, ReminderNotification::class);

        $task->update(['status' => 'done']);
        ReminderSent::query()->delete();
        $this->artisan('reminders:send');
        Notification::assertSentToTimes($this->editor, ReminderNotification::class, 1);
    }

    public function test_the_daily_digest(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow('2026-12-03 03:00:00'); // 06:00 in Nairobi
        Task::create(['project_id' => $this->project->id, 'assignee_id' => $this->editor->id, 'title' => 'Pay the mason', 'due_on' => '2026-12-03', 'due_time' => '16:00', 'status' => 'open']);
        Task::create(['project_id' => $this->project->id, 'assignee_id' => $this->editor->id, 'title' => 'Order sand', 'due_on' => '2026-12-01', 'status' => 'open']);
        Task::create(['project_id' => $this->project->id, 'assignee_id' => $this->editor->id, 'title' => 'Done already', 'due_on' => '2026-12-01', 'status' => 'done']);
        $event = CalendarEvent::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Site visit', 'starts_at' => CarbonImmutable::parse('2026-12-03 07:00', 'UTC')]);
        $event->attendees()->attach($this->editor->id, ['response' => 'accepted']);
        $this->viewer->forceFill(['preferences' => ['daily_digest' => false]])->save();

        $this->artisan('digest:daily')->assertSuccessful();
        $this->artisan('digest:daily');

        Notification::assertSentToTimes($this->editor, DailyDigestNotification::class, 1);
        Notification::assertSentTo($this->editor, DailyDigestNotification::class, fn ($n) => $n->digest['events'] === ['10:00 — Site visit']
            && $n->digest['due'] === ['Pay the mason at 16:00 (' . $this->project->name . ')']
            && count($n->digest['overdue']) === 1);
        // Nothing to say to the stranger; the viewer turned it off.
        Notification::assertNotSentTo($this->stranger, DailyDigestNotification::class);
        Notification::assertNotSentTo($this->viewer, DailyDigestNotification::class);
    }
}
