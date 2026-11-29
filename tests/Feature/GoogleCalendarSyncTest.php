<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\GoogleCalendarAccount;
use App\Models\GoogleEventLink;
use App\Models\Project;
use App\Models\User;
use App\Notifications\EventInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GoogleCalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $editor;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google.client_id' => 'client-id',
            'services.google.client_secret' => 'client-secret',
            'app.display_timezone' => 'Africa/Nairobi',
        ]);
        $this->owner = User::factory()->create(['role' => 'client']);
        $this->editor = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->editor->id, ['role' => 'editor']);
    }

    private function connect(User $user, array $attributes = []): GoogleCalendarAccount
    {
        return GoogleCalendarAccount::create($attributes + [
            'user_id' => $user->id,
            'google_email' => 'someone@example.test',
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHour(),
            'calendar_id' => 'najenga-cal',
        ]);
    }

    private function event(array $attributes = []): CalendarEvent
    {
        $event = CalendarEvent::create($attributes + [
            'project_id' => $this->project->id,
            'user_id' => $this->owner->id,
            'title' => 'Site meeting',
            'starts_at' => CarbonImmutable::parse('2026-12-10 07:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2026-12-10 08:00', 'UTC'),
        ]);
        $event->attendees()->attach([$this->owner->id => ['response' => 'accepted'], $this->editor->id => ['response' => 'pending']]);

        return $event;
    }

    public function test_connecting_sends_people_to_google_for_their_calendar_only(): void
    {
        $response = $this->actingAs($this->owner)->get('/settings/google/connect');

        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertStringContainsString('calendar.app.created', $query['scope']);
        $this->assertSame(session('google_calendar_state'), $query['state']);
    }

    public function test_connect_is_hidden_until_google_is_set_up(): void
    {
        config(['services.google.client_id' => null]);
        $this->actingAs($this->owner)->get('/settings/google/connect')->assertNotFound();
    }

    public function test_the_callback_keeps_the_tokens_encrypted_makes_the_calendar_and_copies_upcoming_events(): void
    {
        $event = $this->event(['starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour()]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600]),
            'openidconnect.googleapis.com/*' => Http::response(['email' => 'olive@example.test']),
            'www.googleapis.com/calendar/v3/calendars' => Http::response(['id' => 'cal-123']),
            'www.googleapis.com/calendar/v3/calendars/cal-123/events' => Http::response(['id' => 'g-1', 'etag' => '"e1"']),
        ]);

        $this->actingAs($this->owner)->withSession(['google_calendar_state' => 'abc'])
            ->get('/settings/google/callback?code=the-code&state=abc')
            ->assertRedirect(route('settings', ['section' => 'google']));

        $account = GoogleCalendarAccount::sole();
        $this->assertSame('olive@example.test', $account->google_email);
        $this->assertSame('new-refresh', $account->refresh_token);
        $this->assertSame('cal-123', $account->calendar_id);
        $this->assertStringNotContainsString('new-refresh', DB::table('google_calendar_accounts')->value('refresh_token'));
        $this->assertSame('g-1', GoogleEventLink::where('event_id', $event->id)->value('google_event_id'));
    }

    public function test_a_callback_with_the_wrong_state_is_refused(): void
    {
        $this->actingAs($this->owner)->withSession(['google_calendar_state' => 'abc'])
            ->get('/settings/google/callback?code=x&state=forged')
            ->assertForbidden();
    }

    public function test_scheduling_puts_the_meeting_in_each_connected_persons_google_calendar(): void
    {
        Notification::fake();
        $this->connect($this->editor);
        Http::fake(['www.googleapis.com/calendar/v3/calendars/najenga-cal/events' => Http::response(['id' => 'g-9', 'etag' => '"e9"'])]);

        $this->actingAs($this->owner)->post('/events', [
            'project_id' => $this->project->id, 'title' => 'Site meeting', 'starts_on' => '2026-12-10',
            'starts_time' => '10:00', 'ends_time' => '11:00', 'attendee_ids' => [$this->editor->id],
        ])->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r['summary'] === 'Site meeting'
            && $r['start']['dateTime'] === '2026-12-10T07:00:00+00:00'
            && $r['extendedProperties']['private']['najenga_event_id'] === (string) CalendarEvent::sole()->id
            && ! isset($r['attendees']));
        $this->assertSame('g-9', GoogleEventLink::where('user_id', $this->editor->id)->value('google_event_id'));
        // The owner isn't connected: nothing sent for them.
        Http::assertSentCount(1);
    }

    public function test_declining_takes_the_copy_out(): void
    {
        $this->connect($this->editor);
        $event = $this->event();
        GoogleEventLink::create(['event_id' => $event->id, 'user_id' => $this->editor->id, 'google_event_id' => 'g-1']);
        Http::fake(['*' => Http::response(null, 204)]);

        $this->actingAs($this->editor)->post("/events/{$event->id}/respond", ['response' => 'declined']);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/events/g-1'));
        $this->assertSame(0, GoogleEventLink::count());
    }

    public function test_moving_it_in_google_moves_it_in_najenga_and_tells_the_others(): void
    {
        Notification::fake();
        $account = $this->connect($this->owner);
        $event = $this->event();
        GoogleEventLink::create(['event_id' => $event->id, 'user_id' => $this->owner->id, 'google_event_id' => 'g-1', 'etag' => '"old"']);
        Http::fake([
            'www.googleapis.com/calendar/v3/calendars/najenga-cal/events?*' => Http::response(['items' => [[
                'id' => 'g-1', 'etag' => '"new"', 'status' => 'confirmed', 'summary' => 'Site meeting (moved)',
                'start' => ['dateTime' => '2026-12-11T14:00:00+03:00'], 'end' => ['dateTime' => '2026-12-11T15:00:00+03:00'],
                'extendedProperties' => ['private' => ['najenga_event_id' => (string) $event->id]],
            ]], 'nextSyncToken' => 'sync-2']),
            'www.googleapis.com/calendar/v3/calendars/najenga-cal/events/*' => Http::response(['id' => 'g-1', 'etag' => '"pushed"']),
        ]);

        $this->artisan('google-calendar:pull')->assertSuccessful();

        $event->refresh();
        $this->assertSame('Site meeting (moved)', $event->title);
        $this->assertSame('2026-12-11 11:00', $event->starts_at->utc()->format('Y-m-d H:i'));
        Notification::assertSentTo($this->editor, EventInvitationNotification::class, fn ($n) => $n->type === 'update');
        $this->assertSame('sync-2', $account->fresh()->sync_token);
        $this->assertNotNull($account->fresh()->last_synced_at);
    }

    public function test_someone_who_may_not_change_it_gets_their_copy_put_back(): void
    {
        $this->connect($this->editor);
        $event = $this->event(['project_id' => null]); // personal: only its organizer changes it
        GoogleEventLink::create(['event_id' => $event->id, 'user_id' => $this->editor->id, 'google_event_id' => 'g-2', 'etag' => '"old"']);
        Http::fake([
            'www.googleapis.com/calendar/v3/calendars/najenga-cal/events?*' => Http::response(['items' => [[
                'id' => 'g-2', 'etag' => '"edited"', 'status' => 'confirmed', 'summary' => 'Hijacked',
                'start' => ['dateTime' => '2026-12-11T14:00:00+03:00'], 'end' => ['dateTime' => '2026-12-11T15:00:00+03:00'],
            ]], 'nextSyncToken' => 's']),
            'www.googleapis.com/calendar/v3/calendars/najenga-cal/events/g-2' => Http::response(['id' => 'g-2', 'etag' => '"restored"']),
        ]);

        $this->artisan('google-calendar:pull');

        $this->assertSame('Site meeting', $event->fresh()->title);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['summary'] === 'Site meeting');
    }

    public function test_deleting_it_in_google_without_rights_declines(): void
    {
        $this->connect($this->editor);
        $event = $this->event(['project_id' => null]);
        GoogleEventLink::create(['event_id' => $event->id, 'user_id' => $this->editor->id, 'google_event_id' => 'g-3']);
        Http::fake(['www.googleapis.com/calendar/v3/calendars/najenga-cal/events?*' => Http::response(['items' => [['id' => 'g-3', 'status' => 'cancelled']], 'nextSyncToken' => 's'])]);

        $this->artisan('google-calendar:pull');

        $this->assertTrue(CalendarEvent::whereKey($event->id)->exists());
        $this->assertSame('declined', $event->attendees()->where('users.id', $this->editor->id)->first()->pivot->response);
    }

    public function test_an_event_added_in_google_becomes_a_personal_event_and_our_own_writes_are_skipped(): void
    {
        $this->connect($this->owner);
        $event = $this->event();
        GoogleEventLink::create(['event_id' => $event->id, 'user_id' => $this->owner->id, 'google_event_id' => 'g-1', 'etag' => '"same"']);
        Http::fake(['www.googleapis.com/calendar/v3/calendars/najenga-cal/events?*' => Http::response(['items' => [
            ['id' => 'g-1', 'etag' => '"same"', 'status' => 'confirmed', 'summary' => 'Unchanged', 'start' => ['dateTime' => '2026-12-10T10:00:00+03:00']],
            ['id' => 'g-new', 'etag' => '"n"', 'status' => 'confirmed', 'summary' => 'Dentist', 'start' => ['date' => '2026-12-20'], 'end' => ['date' => '2026-12-21']],
        ], 'nextSyncToken' => 's'])]);

        $this->artisan('google-calendar:pull');

        $this->assertSame('Site meeting', $event->fresh()->title);
        $personal = CalendarEvent::where('title', 'Dentist')->sole();
        $this->assertNull($personal->project_id);
        $this->assertTrue($personal->all_day);
        $this->assertSame($this->owner->id, $personal->user_id);
        // Only its owner sees it.
        $this->assertFalse($this->editor->can('view', $personal));
    }

    public function test_access_removed_in_google_is_shown_and_nothing_breaks(): void
    {
        $account = $this->connect($this->owner, ['token_expires_at' => now()->subHour()]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->artisan('google-calendar:pull')->assertSuccessful();

        $this->assertStringContainsString('connect it again', $account->fresh()->error);
    }

    public function test_disconnecting_revokes_and_forgets(): void
    {
        $this->connect($this->owner);
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response()]);

        $this->actingAs($this->owner)->delete('/settings/google')->assertRedirect();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'revoke') && $r['token'] === 'refresh');
        $this->assertSame(0, GoogleCalendarAccount::count());
    }

    // ── To-dos ───────────────────────────────────────────────────────────

    public function test_a_dated_to_do_goes_in_its_assignees_calendar(): void
    {
        $this->connect($this->editor);
        Http::fake(['www.googleapis.com/calendar/v3/calendars/najenga-cal/events' => Http::response(['id' => 't-1', 'etag' => '"t1"'])]);

        $this->actingAs($this->owner)->post('/tasks', [
            'project_id' => $this->project->id, 'title' => 'Book the crane', 'due_on' => '2026-12-03', 'due_time' => '14:30', 'assignee_id' => $this->editor->id,
        ])->assertSessionHasNoErrors();

        $task = \App\Models\Task::sole();
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r['summary'] === 'To-do: Book the crane'
            && $r['start']['dateTime'] === '2026-12-03T14:30:00+03:00'
            && $r['transparency'] === 'transparent'
            && $r['extendedProperties']['private']['najenga_task_id'] === (string) $task->id);
        $this->assertSame('t-1', \App\Models\GoogleTaskLink::where('user_id', $this->editor->id)->value('google_event_id'));
    }

    public function test_a_to_do_without_a_day_stays_out_of_the_calendar(): void
    {
        $this->connect($this->owner);
        Http::fake();

        $this->actingAs($this->owner)->post('/tasks', ['project_id' => $this->project->id, 'title' => 'Someday']);

        Http::assertNothingSent();
    }

    public function test_reassigning_moves_it_and_ticking_off_takes_it_out(): void
    {
        $this->connect($this->owner);
        $this->connect($this->editor, ['google_email' => 'e@example.test']);
        $task = \App\Models\Task::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Pay the mason', 'due_on' => '2026-12-05', 'status' => 'open']);
        \App\Models\GoogleTaskLink::create(['task_id' => $task->id, 'user_id' => $this->owner->id, 'google_event_id' => 'old-copy']);
        Http::fake([
            '*/events/old-copy' => Http::response(null, 204),
            'www.googleapis.com/calendar/v3/calendars/najenga-cal/events' => Http::response(['id' => 'new-copy', 'etag' => '"n"']),
            '*/events/new-copy' => Http::response(null, 204),
        ]);

        $this->actingAs($this->owner)->patch("/tasks/{$task->id}", ['title' => 'Pay the mason', 'due_on' => '2026-12-05', 'assignee_id' => $this->editor->id]);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/events/old-copy'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['start']['date'] === '2026-12-05' && $r['end']['date'] === '2026-12-06');
        $this->assertSame(['new-copy'], \App\Models\GoogleTaskLink::pluck('google_event_id')->all());

        $this->actingAs($this->editor)->post("/tasks/{$task->id}/toggle");
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/events/new-copy'));
        $this->assertSame(0, \App\Models\GoogleTaskLink::count());
    }

    public function test_moving_a_to_do_in_google_changes_its_day_and_deleting_it_ticks_it_off(): void
    {
        $this->connect($this->owner);
        $moved = \App\Models\Task::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Order sand', 'due_on' => '2026-12-05', 'status' => 'open']);
        $deleted = \App\Models\Task::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Pay the mason', 'due_on' => '2026-12-06', 'status' => 'open']);
        \App\Models\GoogleTaskLink::create(['task_id' => $moved->id, 'user_id' => $this->owner->id, 'google_event_id' => 'g-moved', 'etag' => '"a"']);
        \App\Models\GoogleTaskLink::create(['task_id' => $deleted->id, 'user_id' => $this->owner->id, 'google_event_id' => 'g-deleted', 'etag' => '"b"']);
        Http::fake(['www.googleapis.com/calendar/v3/calendars/najenga-cal/events?*' => Http::response(['items' => [
            ['id' => 'g-moved', 'etag' => '"a2"', 'status' => 'confirmed', 'summary' => 'To-do: Order river sand',
                'start' => ['dateTime' => '2026-12-08T09:00:00+03:00'], 'extendedProperties' => ['private' => ['najenga_task_id' => (string) $moved->id]]],
            ['id' => 'g-deleted', 'status' => 'cancelled'],
        ], 'nextSyncToken' => 's'])]);

        $this->artisan('google-calendar:pull');

        $moved->refresh();
        $this->assertSame(['Order river sand', '2026-12-08', '09:00'], [$moved->title, $moved->due_on->toDateString(), substr($moved->due_time, 0, 5)]);
        $this->assertSame('done', $deleted->fresh()->status);
        $this->assertSame($this->owner->id, $deleted->fresh()->completed_by);
        // Not mistaken for events added in Google.
        $this->assertSame(0, CalendarEvent::count());
    }

    public function test_someone_who_may_not_edit_a_to_do_gets_their_copy_put_back(): void
    {
        $viewer = User::factory()->create(['role' => 'client']);
        $this->project->users()->attach($viewer->id, ['role' => 'viewer']);
        $this->connect($viewer);
        $task = \App\Models\Task::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'assignee_id' => $viewer->id, 'title' => 'Check the slab', 'due_on' => '2026-12-05', 'status' => 'open']);
        \App\Models\GoogleTaskLink::create(['task_id' => $task->id, 'user_id' => $viewer->id, 'google_event_id' => 'g-v', 'etag' => '"v"']);
        Http::fake([
            'www.googleapis.com/calendar/v3/calendars/najenga-cal/events?*' => Http::response(['items' => [
                ['id' => 'g-v', 'etag' => '"v2"', 'status' => 'confirmed', 'summary' => 'To-do: Check the slab', 'start' => ['date' => '2026-12-20']],
            ], 'nextSyncToken' => 's']),
            '*/events/g-v' => Http::response(['id' => 'g-v', 'etag' => '"v3"']),
        ]);

        $this->artisan('google-calendar:pull');

        $this->assertSame('2026-12-05', $task->fresh()->due_on->toDateString());
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['start']['date'] === '2026-12-05');
    }
}
