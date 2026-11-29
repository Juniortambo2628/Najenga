<?php

namespace App\Services\Calendar;

use App\Models\CalendarEvent;
use App\Models\User;

/**
 * An event as an iCalendar file (RFC 5545), the "add to calendar" file every
 * calendar app opens: Google, Apple, Outlook. A request carries the invite;
 * a cancel removes it again.
 */
class Ics
{
    /** @param  'REQUEST'|'CANCEL'|'PUBLISH'  $method */
    public function event(CalendarEvent $event, string $method = 'REQUEST', ?User $for = null): string
    {
        $event->loadMissing(['organizer', 'attendees', 'project']);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . config('app.name') . '//Calendar//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:' . $method,
            'BEGIN:VEVENT',
            'UID:' . $event->uid,
            'SEQUENCE:' . (int) $event->sequence,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        ];

        if ($event->all_day) {
            $tz = config('app.display_timezone');
            $lines[] = 'DTSTART;VALUE=DATE:' . $event->starts_at->setTimezone($tz)->format('Ymd');
            $lines[] = 'DTEND;VALUE=DATE:' . $event->endsAt()->setTimezone($tz)->format('Ymd');
        } else {
            $lines[] = 'DTSTART:' . $event->starts_at->utc()->format('Ymd\THis\Z');
            $lines[] = 'DTEND:' . $event->endsAt()->utc()->format('Ymd\THis\Z');
        }

        $lines[] = 'SUMMARY:' . $this->escape($event->title);
        $description = trim(implode("\n", array_filter([
            $event->description,
            $event->project ? 'Project: ' . $event->project->name : null,
            route('calendar.index', ['date' => $event->starts_at->setTimezone(config('app.display_timezone'))->toDateString()]),
        ])));
        $lines[] = 'DESCRIPTION:' . $this->escape($description);
        if ($event->location) {
            $lines[] = 'LOCATION:' . $this->escape($event->location);
        }
        $lines[] = 'STATUS:' . ($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED');

        if ($event->organizer) {
            $lines[] = 'ORGANIZER;CN=' . $this->param($event->organizer->name) . ':mailto:' . $event->organizer->email;
        }
        foreach ($event->attendees as $attendee) {
            $state = ['accepted' => 'ACCEPTED', 'declined' => 'DECLINED', 'tentative' => 'TENTATIVE'][$attendee->pivot->response ?? ''] ?? 'NEEDS-ACTION';
            $lines[] = 'ATTENDEE;CN=' . $this->param($attendee->name) . ';ROLE=REQ-PARTICIPANT;PARTSTAT=' . $state . ';RSVP=TRUE:mailto:' . $attendee->email;
        }

        foreach ($method === 'CANCEL' ? [] : $event->reminderMinutes() as $minutes) {
            array_push($lines, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . $this->escape($event->title), 'TRIGGER:-PT' . $minutes . 'M', 'END:VALARM');
        }

        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map([$this, 'fold'], $lines)) . "\r\n";
    }

    private function escape(?string $text): string
    {
        return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\;", "\\,", "\\n", "\\n"], (string) $text);
    }

    private function param(string $value): string
    {
        return '"' . str_replace('"', "'", $value) . '"';
    }

    /** Lines longer than 75 octets continue on the next, after a space. */
    private function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        while (strlen($line) > 75) {
            $cut = 75;
            // Never split a multi-byte character.
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
        }

        return $out . $line;
    }
}
