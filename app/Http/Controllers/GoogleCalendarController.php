<?php

namespace App\Http\Controllers;

use App\Jobs\SyncEventToGoogle;
use App\Models\CalendarEvent;
use App\Models\GoogleCalendarAccount;
use App\Services\Calendar\GoogleCalendar;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Settings → Google Calendar: connect, and disconnect. */
class GoogleCalendarController extends Controller
{
    public function __construct(protected GoogleCalendar $google)
    {
    }

    public function connect(Request $request)
    {
        abort_unless(GoogleCalendar::configured(), 404);

        $state = Str::random(40);
        $request->session()->put('google_calendar_state', $state);

        return redirect()->away($this->google->authorizationUrl($state));
    }

    public function callback(Request $request)
    {
        abort_unless(GoogleCalendar::configured(), 404);
        $expected = $request->session()->pull('google_calendar_state');

        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('settings', ['section' => 'google'])->with('error', 'Google Calendar wasn\'t connected.');
        }
        abort_unless($expected && hash_equals($expected, (string) $request->query('state')), 403, 'This sign-in link has expired: try connecting again.');

        try {
            $token = $this->google->exchangeCode($request->query('code'));
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('settings', ['section' => 'google'])->with('error', 'Google didn\'t accept the sign-in: try again.');
        }

        $user = $request->user();
        $account = GoogleCalendarAccount::updateOrCreate(['user_id' => $user->id], [
            'google_email' => $token['email'],
            'access_token' => $token['access_token'],
            // Google sends a refresh token only the first time: keep the old one otherwise.
            'refresh_token' => $token['refresh_token'] ?? $user->googleCalendar?->refresh_token,
            'token_expires_at' => now()->addSeconds($token['expires_in']),
            'error' => null,
        ]);

        try {
            $this->google->ensureCalendar($account);
        } catch (\Throwable $e) {
            report($e);
            $account->update(['error' => 'Couldn\'t make the Najenga calendar in Google: try again.']);
        }

        // Their upcoming events, into Google.
        CalendarEvent::visibleTo($user)
            ->where('starts_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhereHas('attendees', fn ($a) => $a->where('users.id', $user->id)))
            ->pluck('id')
            ->each(fn ($id) => SyncEventToGoogle::dispatch($user->id, $id));

        // And their open to-dos with a day: given to them, or added by them for nobody.
        \App\Models\Task::open()->visibleTo($user)
            ->whereNotNull('due_on')
            ->where('due_on', '>=', now(config('app.display_timezone'))->subDays(7)->toDateString())
            ->where(fn ($q) => $q->where('assignee_id', $user->id)->orWhere(fn ($q) => $q->whereNull('assignee_id')->where('user_id', $user->id)))
            ->pluck('id')
            ->each(fn ($id) => \App\Jobs\SyncTaskToGoogle::dispatch($user->id, $id));

        return redirect()->route('settings', ['section' => 'google'])->with('success', 'Google Calendar connected: your meetings and flights will appear in a calendar called "' . config('app.name') . '".');
    }

    public function disconnect(Request $request)
    {
        $account = $request->user()->googleCalendar;
        if ($account) {
            try {
                $this->google->revoke($account);
            } catch (\Throwable $e) {
                report($e);
            }
            \App\Models\GoogleEventLink::where('user_id', $request->user()->id)->delete();
            \App\Models\GoogleTaskLink::where('user_id', $request->user()->id)->delete();
            $account->delete();
        }

        return redirect()->route('settings', ['section' => 'google'])->with('success', 'Google Calendar disconnected. The "' . config('app.name') . '" calendar stays in your Google account until you remove it.');
    }
}
