<?php

namespace App\Console\Commands;

use App\Models\GoogleCalendarAccount;
use App\Services\Calendar\GoogleCalendar;
use App\Services\Calendar\GooglePull;
use Illuminate\Console\Command;

/** Brings back what people changed in their Google "Najenga" calendars. */
class PullGoogleCalendars extends Command
{
    protected $signature = 'google-calendar:pull';

    protected $description = 'Read changes from connected Google Calendars into Najenga';

    public function handle(GooglePull $pull): int
    {
        if (! GoogleCalendar::configured()) {
            return self::SUCCESS;
        }

        $applied = 0;
        GoogleCalendarAccount::with('user')->whereNotNull('calendar_id')->each(function (GoogleCalendarAccount $account) use ($pull, &$applied) {
            try {
                $applied += $pull->pull($account);
            } catch (\Throwable $e) {
                report($e);
                $account->update(['error' => 'Couldn\'t reach Google Calendar; trying again shortly.']);
            }
        });

        $this->info("Google Calendar: {$applied} change(s) brought back.");

        return self::SUCCESS;
    }
}
