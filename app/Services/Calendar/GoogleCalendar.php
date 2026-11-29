<?php

namespace App\Services\Calendar;

use App\Models\CalendarEvent;
use App\Models\GoogleCalendarAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Google's Calendar API over plain HTTPS: signing in (OAuth), the "Najenga"
 * calendar in a person's account, and putting events in it or reading back
 * what changed there.
 */
class GoogleCalendar
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    public const API = 'https://www.googleapis.com/calendar/v3';

    public const SCOPES = ['openid', 'email', 'https://www.googleapis.com/auth/calendar.app.created'];

    public static function configured(): bool
    {
        return (bool) config('services.google.client_id') && (bool) config('services.google.client_secret');
    }

    public function redirectUri(): string
    {
        return config('services.google.calendar_redirect') ?: route('settings.google.callback');
    }

    /** Where to send someone to allow Najenga into their calendar. */
    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            // A refresh token, so the sync keeps working when they're away.
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    /** @return array{access_token: string, refresh_token: ?string, expires_in: int, email: ?string} */
    public function exchangeCode(string $code): array
    {
        $token = Http::asForm()->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ])->throw()->json();

        $email = Http::withToken($token['access_token'])->get(self::USERINFO_URL)->json('email');

        return [
            'access_token' => $token['access_token'],
            'refresh_token' => $token['refresh_token'] ?? null,
            'expires_in' => (int) ($token['expires_in'] ?? 3600),
            'email' => $email,
        ];
    }

    public function revoke(GoogleCalendarAccount $account): void
    {
        Http::asForm()->post(self::REVOKE_URL, ['token' => $account->refresh_token ?: $account->access_token]);
    }

    /** The calendar Najenga keeps its events in, made in their account the first time. */
    public function ensureCalendar(GoogleCalendarAccount $account): string
    {
        if ($account->calendar_id) {
            return $account->calendar_id;
        }

        $id = $this->api($account)->post(self::API . '/calendars', [
            'summary' => config('app.name'),
            'description' => 'Meetings, site visits and flights from ' . config('app.name') . '. Changes here go back to ' . config('app.name') . '.',
            'timeZone' => config('app.display_timezone'),
        ])->throw()->json('id');
        $account->update(['calendar_id' => $id]);

        return $id;
    }

    /**
     * Put the event in their calendar, or update their copy.
     *
     * @return array{id: string, etag: ?string}
     */
    public function upsert(GoogleCalendarAccount $account, CalendarEvent $event, ?string $googleId = null): array
    {
        return $this->upsertBody($account, $this->body($event), $googleId);
    }

    /**
     * Put a to-do in their calendar, or update their copy.
     *
     * @return array{id: string, etag: ?string}
     */
    public function upsertTask(GoogleCalendarAccount $account, \App\Models\Task $task, ?string $googleId = null): array
    {
        return $this->upsertBody($account, $this->taskBody($task), $googleId);
    }

    /** @return array{id: string, etag: ?string} */
    private function upsertBody(GoogleCalendarAccount $account, array $body, ?string $googleId): array
    {
        $calendar = rawurlencode($this->ensureCalendar($account));

        if ($googleId) {
            $response = $this->api($account)->put(self::API . "/calendars/{$calendar}/events/" . rawurlencode($googleId), $body);
            // Deleted on their side meanwhile: put it back.
            if (! in_array($response->status(), [404, 410], true)) {
                $response->throw();

                return ['id' => $response->json('id'), 'etag' => $response->json('etag')];
            }
        }

        $response = $this->api($account)->post(self::API . "/calendars/{$calendar}/events", $body)->throw();

        return ['id' => $response->json('id'), 'etag' => $response->json('etag')];
    }

    public function delete(GoogleCalendarAccount $account, string $googleId): void
    {
        if (! $account->calendar_id) {
            return;
        }
        $response = $this->api($account)->delete(self::API . '/calendars/' . rawurlencode($account->calendar_id) . '/events/' . rawurlencode($googleId));
        if (! in_array($response->status(), [204, 200, 404, 410], true)) {
            $response->throw();
        }
    }

    /**
     * What changed in their Najenga calendar since the last read: every event
     * the first time (from a month back), then only changes.
     *
     * @return array{items: array<int, array<string, mixed>>, sync_token: ?string}|null  null when the sync token expired (start over)
     */
    public function changes(GoogleCalendarAccount $account): ?array
    {
        $calendar = rawurlencode($this->ensureCalendar($account));
        $items = [];
        $page = null;

        do {
            $query = array_filter([
                'pageToken' => $page,
                'syncToken' => $account->sync_token,
                'timeMin' => $account->sync_token ? null : now()->subMonth()->toRfc3339String(),
                'showDeleted' => 'true',
                'singleEvents' => 'true',
                'maxResults' => 250,
            ]);
            $response = $this->api($account)->get(self::API . "/calendars/{$calendar}/events", $query);
            if ($response->status() === 410) {
                return null;
            }
            $response->throw();
            array_push($items, ...($response->json('items') ?? []));
            $page = $response->json('nextPageToken');
        } while ($page);

        return ['items' => $items, 'sync_token' => $response->json('nextSyncToken')];
    }

    /** The event as Google wants it. Nobody else is listed, so Google emails nobody. */
    public function body(CalendarEvent $event): array
    {
        $tz = config('app.display_timezone');
        $times = $event->all_day
            ? ['start' => ['date' => $event->starts_at->setTimezone($tz)->toDateString()], 'end' => ['date' => $event->endsAt()->setTimezone($tz)->toDateString()]]
            : ['start' => ['dateTime' => $event->starts_at->toRfc3339String(), 'timeZone' => $tz], 'end' => ['dateTime' => $event->endsAt()->toRfc3339String(), 'timeZone' => $tz]];

        return [
            'summary' => $event->title,
            'description' => trim(implode("\n\n", array_filter([
                $event->description,
                $event->project ? 'Project: ' . $event->project->name : null,
                route('calendar.index', ['date' => $event->starts_at->setTimezone($tz)->toDateString()]),
            ]))),
            'location' => $event->location,
            ...$times,
            'reminders' => [
                'useDefault' => false,
                'overrides' => array_map(fn ($m) => ['method' => 'popup', 'minutes' => min($m, 40320)], array_slice($event->reminderMinutes(), 0, 5)),
            ],
            'extendedProperties' => ['private' => ['najenga_event_id' => (string) $event->id]],
        ];
    }

    /**
     * A to-do as a Google event: all day on its day, or half an hour at its
     * time, with a reminder an hour before when it has one.
     */
    public function taskBody(\App\Models\Task $task): array
    {
        $tz = config('app.display_timezone');
        $day = $task->due_on->format('Y-m-d');

        if ($task->due_time) {
            $start = \Carbon\CarbonImmutable::parse($day . ' ' . $task->due_time, $tz);
            $times = [
                'start' => ['dateTime' => $start->toRfc3339String(), 'timeZone' => $tz],
                'end' => ['dateTime' => $start->addMinutes(30)->toRfc3339String(), 'timeZone' => $tz],
            ];
            $reminders = ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 60]]];
        } else {
            $times = ['start' => ['date' => $day], 'end' => ['date' => \Carbon\CarbonImmutable::parse($day)->addDay()->toDateString()]];
            $reminders = ['useDefault' => false, 'overrides' => []];
        }

        return [
            'summary' => 'To-do: ' . $task->title,
            'description' => trim(implode("\n\n", array_filter([
                $task->notes ? \App\Services\Mentions::plain($task->notes) : null,
                $task->project ? 'Project: ' . $task->project->name : null,
                'Tick it off in ' . config('app.name') . ', or delete it here when it\'s done.',
                route('tasks.index', ['task' => $task->id]),
            ]))),
            ...$times,
            // Shown as free time: a to-do doesn't block the day.
            'transparency' => 'transparent',
            'reminders' => $reminders,
            'extendedProperties' => ['private' => ['najenga_task_id' => (string) $task->id]],
        ];
    }

    /** An authorized request, refreshing the access token first when it's about to expire. */
    private function api(GoogleCalendarAccount $account): PendingRequest
    {
        if ($account->token_expires_at && $account->token_expires_at->subMinute()->isPast()) {
            $this->refresh($account);
        }

        return Http::withToken($account->access_token)->acceptJson()->timeout(20);
    }

    private function refresh(GoogleCalendarAccount $account): void
    {
        if (! $account->refresh_token) {
            throw new GoogleAccessRevoked('No refresh token: connect Google Calendar again.');
        }

        $response = Http::asForm()->post(self::TOKEN_URL, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $account->refresh_token,
            'grant_type' => 'refresh_token',
        ]);
        if ($response->status() === 400 || $response->status() === 401) {
            // Access was removed on Google's side.
            throw new GoogleAccessRevoked('Google Calendar access was removed: connect it again.');
        }
        $response->throw();

        $account->update([
            'access_token' => $response->json('access_token'),
            'token_expires_at' => now()->addSeconds((int) $response->json('expires_in', 3600)),
            'error' => null,
        ]);
    }
}
