<?php

namespace App\Services\Tasks;

use Carbon\CarbonImmutable;

/**
 * Finds what an uploaded document asks of the people on a project: the
 * flights on a ticket, the last day of a quotation, when an invoice is due, a
 * meeting or site visit and its time, a deadline. Rules, not a model: each
 * kind is a pattern this project has taught it.
 *
 * Every suggestion: kind, title, notes, due_on (Y-m-d|null), due_time
 * (H:i|null), as_event (a meeting or flight belongs on the calendar),
 * location.
 */
class TaskDetector
{
    private const MONTHS = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';

    private const WEEKDAY = '(?:mon|tue|wed|thu|fri|sat|sun)[a-z]*\.?,?\s*';

    private const EVENT_WORDS = [
        'site visit' => 'Site visit', 'site meeting' => 'Site meeting', 'inspection' => 'Inspection',
        'handover' => 'Handover', 'hand-over' => 'Handover', 'walkthrough' => 'Walkthrough', 'walk-through' => 'Walkthrough',
        'meeting' => 'Meeting', 'appointment' => 'Appointment', 'consultation' => 'Consultation', 'interview' => 'Interview',
        'delivery' => 'Delivery', 'installation' => 'Installation',
    ];

    private const DEADLINE_WORDS = 'deadline|due\s+(?:by|on)|submit(?:ted)?\s+(?:by|before|no\s+later\s+than)|no\s+later\s+than|on\s+or\s+before|expires?\s+on|closes?\s+on';

    /**
     * @param  string  $text  the document's text (OCR or its text layer)
     * @param  array{kind?: string, document?: array<string, mixed>|null}  $reading  what ReceiptReader made of it
     * @param  CarbonImmutable|null  $today  the day it was uploaded, for dates written without a year
     * @return array<int, array<string, mixed>>
     */
    public function detect(string $text, array $reading = [], ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now(config('app.display_timezone'))->startOfDay();
        $kind = $reading['kind'] ?? null;
        $found = [];

        if ($kind === 'flight' || $this->looksLikeFlight($text)) {
            array_push($found, ...$this->flights($text, $today));
        }

        $document = $reading['document'] ?? null;
        if (is_array($document) && ($document['type'] ?? null) === 'quote') {
            $found[] = $this->quote($document);
        } elseif (is_array($document) && ($document['type'] ?? null) === 'invoice') {
            $found[] = $this->invoice($document);
        }

        // Meetings and deadlines in letters, minutes, programmes — not on a
        // flight ticket or a bill, whose own dates were read above.
        if (! in_array($kind, ['flight', 'payments', 'receipt'], true) && ! is_array($document)) {
            array_push($found, ...$this->events($text, $today));
            array_push($found, ...$this->deadlines($text, $today));
            array_push($found, ...$this->tableRows($text, $today));
        }

        return $this->unique(array_values(array_filter($found)));
    }

    // ── Flights ───────────────────────────────────────────────────────────

    private function looksLikeFlight(string $text): bool
    {
        return (bool) preg_match('/\b(?:boarding\s*pass|e-?ticket|itinerary|PNR|booking\s*ref(?:erence)?)\b/i', $text)
            && (bool) preg_match('/\bflight\b|\b[A-Z0-9]{2}\s?\d{2,4}\b.*\b[A-Z]{3}\b/i', $text);
    }

    /** One suggestion per flight: its number, route, day and departure time. */
    private function flights(string $text, CarbonImmutable $today): array
    {
        $lines = preg_split('/\R/', $text);
        $flights = [];

        foreach ($lines as $i => $line) {
            $date = $this->firstDate($line, $today);
            if (! $date || preg_match('/payment|issued|booked|purchase|booking\s*date|date\s*of\s*issue/i', $line)) {
                continue;
            }

            // The segment: this line and the few after it, up to the next
            // date (a ticket lays one flight out over a block of lines, blank
            // lines between them not counted); the line before only when the
            // flight is written above its date.
            $block = $line;
            $taken = 0;
            foreach (array_slice($lines, $i + 1, 20) as $next) {
                // Up to the next flight's date, or the fare summary after the last one.
                if ($this->firstDate($next, $today) || preg_match('/^\s*(?:summary|outbound|return|total|fare|price)\b/i', $next)) {
                    break;
                }
                if (trim($next) === '') {
                    continue;
                }
                $block .= "\n" . $next;
                if (++$taken === 12) {
                    break;
                }
            }
            if (! $this->flightNumber($block) && ! $this->route($block) && $i > 0) {
                $block = $lines[$i - 1] . "\n" . $block;
            }
            $number = $this->flightNumber($block);
            $route = $this->route($block);
            if (! $number && ! $route) {
                continue;
            }

            $time = $this->departureTime($block);
            $key = ($number ?? '') . $date . ($route ? implode('', $route) : '');
            if (isset($flights[$key])) {
                continue;
            }

            $label = trim(implode(' ', array_filter([
                'Flight',
                $number,
                $route ? "{$route[0]} → {$route[1]}" : null,
            ])));

            $flights[$key] = [
                'kind' => 'flight',
                'title' => $label,
                'notes' => trim(implode("\n", array_filter([
                    $this->bookingReference($text) ? 'Booking reference ' . $this->bookingReference($text) : null,
                    $time ? 'Departs ' . $time . ' — be at the airport early.' : 'Check the departure time on the ticket.',
                ]))),
                'due_on' => $date,
                'due_time' => $time,
                'as_event' => true,
                'location' => $route[0] ?? null,
            ];
        }

        return array_values($flights);
    }

    private function flightNumber(string $block): ?string
    {
        if (preg_match('/\bflight\s*(?:no\.?|number|#)?\s*:?\s*([A-Z0-9]{2})\s?(\d{2,4})\b/i', $block, $m)
            || preg_match('/\b(KQ|JM|5H|P2|B5|ET|WB|QR|EK|TK|KL|BA|FZ|UR|TC|PW|4Z)\s?(\d{2,4})\b/', $block, $m)) {
            return strtoupper($m[1]) . ' ' . $m[2];
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null airport codes, from and to */
    private function route(string $block): ?array
    {
        // "NBO - KIS", "NBO to KIS", or set out in columns on a line of their
        // own with the flight's length between them ("NBO   1h   KIS").
        if (preg_match_all('/\b([A-Z]{3})\s*(?:-|–|—|→|>|to)\s*([A-Z]{3})\b/', $block, $mm, PREG_SET_ORDER)
            || preg_match_all('/^\s*([A-Z]{3})\s+(?:\d{1,2}\s*h(?:\s*\d{1,2}\s*m)?\s+)?([A-Z]{3})\s*$/m', $block, $mm, PREG_SET_ORDER)
            // or each on a line of its own, the departure first ("NBO" … "KIS")
            || (preg_match_all('/^\s*([A-Z]{3})\s*$/m', $block, $codes) && count($codes[1]) >= 2 && ($mm = [[null, $codes[1][0], $codes[1][count($codes[1]) - 1]]]))) {
            foreach ($mm as $m) {
                if (! array_intersect([$m[1], $m[2]], ['KES', 'USD', 'EUR', 'PNR', 'REF']) && $m[1] !== $m[2]) {
                    return [$m[1], $m[2]];
                }
            }
        }

        return null;
    }

    private function departureTime(string $block): ?string
    {
        // A labelled departure first; else the first time on the block.
        if (preg_match('/\b(?:dep(?:art(?:s|ure)?)?|std|etd)\b[^0-9\n]{0,12}' . $this->timePattern() . '/i', $block, $m)) {
            return $this->toTime($m[1], $m[2] ?? null, $m[3] ?? null);
        }
        // Else the first clock time ("14:00"), before anything like a flight's
        // length ("1h"), which would read as one o'clock.
        if (preg_match('/(?<![\d:])([01]?\d|2[0-3]):([0-5]\d)(?![\d:])/', $block, $m)) {
            return $this->toTime($m[1], $m[2], null);
        }

        return $this->firstTime($block);
    }

    private function bookingReference(string $text): ?string
    {
        // The label in any case ("Booking Reference / PNR"); the code itself in
        // capitals, so the end of a word ("Ref|erence") isn't taken for one.
        // The code may run on from its label ("PNRX68FYC"), as some PDF readers give it.
        if (preg_match('/(?:PNR|booking\s*(?:reference|ref|code)|reservation\s*(?:code|number)|confirmation\s*(?:code|number))(?:\s*\/\s*PNR)?\s*[:\/#]?\s*((?-i:[A-Z0-9]{6}))(?![A-Za-z0-9])/i', $text, $m)) {
            return $m[1];
        }

        return null;
    }

    // ── Quotations and invoices ──────────────────────────────────────────

    private function quote(array $doc): array
    {
        $from = $doc['issuer'] ? ' from ' . $doc['issuer'] : '';

        return [
            'kind' => 'quote',
            'title' => 'Decide on the quotation' . $from,
            'notes' => trim(implode("\n", array_filter([
                $doc['number'] ? 'Quotation ' . $doc['number'] : null,
                $doc['total'] ? 'Total ' . ($doc['currency'] ?? 'KES') . ' ' . number_format((float) $doc['total'], 2) : null,
                $doc['valid_until'] ? 'The price holds until this day.' : null,
            ]))) ?: null,
            'due_on' => $doc['valid_until'] ?? null,
            'due_time' => null,
            'as_event' => false,
            'location' => null,
        ];
    }

    private function invoice(array $doc): array
    {
        $amount = $doc['balance'] ?? $doc['total'] ?? null;

        return [
            'kind' => 'invoice',
            'title' => trim('Pay invoice ' . ($doc['number'] ?? '') . ($doc['issuer'] ? ' from ' . $doc['issuer'] : '')),
            'notes' => $amount ? 'Amount due ' . ($doc['currency'] ?? 'KES') . ' ' . number_format((float) $amount, 2) : null,
            'due_on' => $doc['due_date'] ?? null,
            'due_time' => null,
            'as_event' => false,
            'location' => null,
        ];
    }

    // ── Meetings and deadlines in running text ───────────────────────────

    private function events(string $text, CarbonImmutable $today): array
    {
        $found = [];
        foreach ($this->sentences($text) as $sentence) {
            $label = null;
            foreach (self::EVENT_WORDS as $word => $name) {
                if (preg_match('/\b' . preg_quote($word, '/') . 's?\b/i', $sentence)) {
                    $label = $name;
                    break;
                }
            }
            if (! $label || ! ($date = $this->firstDate($sentence, $today))) {
                continue;
            }

            $location = $this->location($sentence);
            $found[] = [
                'kind' => 'meeting',
                'title' => $label . ($location ? ' at ' . $location : ''),
                'notes' => $this->tidy($sentence),
                'due_on' => $date,
                'due_time' => $this->firstTime($sentence),
                'as_event' => true,
                'location' => $location,
            ];
        }

        return $found;
    }

    private function deadlines(string $text, CarbonImmutable $today): array
    {
        $found = [];
        foreach ($this->sentences($text) as $sentence) {
            $asked = preg_match('/\b(?:' . self::DEADLINE_WORDS . ')\b/i', $sentence)
                || preg_match('/\b(?:by|before)\s+(?:the\s+)?(?:\d|' . self::MONTHS . '|' . self::WEEKDAY . ')/i', $sentence);
            if (! $asked || ! ($date = $this->firstDate($sentence, $today))) {
                continue;
            }
            foreach (array_keys(self::EVENT_WORDS) as $word) {
                if (stripos($sentence, $word) !== false) {
                    continue 2; // a meeting, found above
                }
            }

            $found[] = [
                'kind' => 'deadline',
                'title' => $this->deadlineTitle($sentence),
                'notes' => $this->tidy($sentence),
                'due_on' => $date,
                'due_time' => $this->firstTime($sentence),
                'as_event' => false,
                'location' => null,
            ];
        }

        return $found;
    }

    /**
     * A table of things to do (a programme of works in Excel, a schedule in
     * Word): rows "Task | Date", read as cells joined by " | ", under a header
     * that names a due date. Each row with a date is a to-do; a meeting or
     * site visit in it is found by events() already.
     */
    private function tableRows(string $text, CarbonImmutable $today): array
    {
        $found = [];
        $dueColumn = null;

        foreach (preg_split('/\R/', $text) as $line) {
            if (! str_contains($line, ' | ')) {
                $dueColumn = null;

                continue;
            }
            $cells = array_map('trim', explode(' | ', $line));

            // A header row: which column holds the date.
            if ($dueColumn === null) {
                foreach ($cells as $i => $cell) {
                    if (preg_match('/^(?:due(?:\s*date)?|deadline|by\s*when|target(?:\s*date)?|completion(?:\s*date)?|finish(?:\s*date)?|end\s*date|date)$/i', $cell)) {
                        $dueColumn = $i;
                        break;
                    }
                }

                continue;
            }

            $date = isset($cells[$dueColumn]) ? $this->firstDate($cells[$dueColumn], $today) : null;
            $title = collect($cells)->except($dueColumn)->first(fn ($c) => preg_match_all('/\p{L}/u', $c) >= 4 && ! $this->firstDate($c, $today));
            if (! $date || ! $title) {
                continue;
            }
            foreach (array_keys(self::EVENT_WORDS) as $word) {
                if (stripos($line, $word) !== false) {
                    continue 2;
                }
            }

            $found[] = [
                'kind' => 'deadline',
                'title' => mb_substr(ucfirst($this->tidy($title)), 0, 120),
                'notes' => $this->tidy(implode(' · ', $cells)),
                'due_on' => $date,
                'due_time' => $this->firstTime($cells[$dueColumn]),
                'as_event' => false,
                'location' => null,
            ];
        }

        return $found;
    }

    /** "Please submit the BQ by 31st July 2026." → "Submit the BQ" */
    private function deadlineTitle(string $sentence): string
    {
        $s = $this->tidy($sentence);
        $s = preg_replace('/^(?:kindly|please|note\s+that|we\s+(?:request|ask)\s+(?:that\s+)?(?:you\s+)?)\s*/i', '', $s);
        $s = preg_replace('/\s*(?:,\s*)?\b(?:' . self::DEADLINE_WORDS . '|by|before|on)\b.*$/i', '', $s);
        $s = trim($s, " .,:;-");

        return $s !== '' && mb_strlen($s) <= 120 ? ucfirst($s) : 'Deadline';
    }

    private function location(string $sentence): ?string
    {
        if (preg_match('/\b(?:venue|location|place)\s*:\s*([^\n.,;]{3,60})/i', $sentence, $m)
            || preg_match('/\b(?:at|in)\s+(?:the\s+)?((?:[A-Z][\w\'\-]*\s?){1,5}(?:site|office|offices|plot|house|hall|hotel|centre|center|road|street|avenue))\b/', $sentence, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    // ── Dates and times ──────────────────────────────────────────────────

    /** The first date written in the text, as Y-m-d. */
    public function firstDate(string $text, CarbonImmutable $today): ?string
    {
        $m = self::MONTHS;
        $wd = self::WEEKDAY;
        $patterns = [
            // 2026-07-31
            '/\b(20\d{2})-(\d{1,2})-(\d{1,2})\b/' => fn ($x) => [$x[3], $x[2], $x[1]],
            // 31st July 2026, Friday 31 July, 31-Jul-26
            // (a month may run into its year, as some PDF readers give it: "Thursday03,December2026")
            '/\b(?:' . $wd . ')?(\d{1,2})(?:st|nd|rd|th)?(?:\s+of)?[\s\-\.,]*(' . $m . ')(?![a-z])\.?(?:[\s\-,]*((?:20)?\d{2})(?![:.]?\d))?/i' => fn ($x) => [$x[1], $x[2], $x[3] ?? null],
            // July 31st, 2026
            '/\b(?:' . $wd . ')?(' . $m . ')\b\.?\s+(\d{1,2})(?![\d:.])(?:st|nd|rd|th)?(?:,?\s*((?:20)?\d{2})(?![:.]?\d))?/i' => fn ($x) => [$x[2], $x[1], $x[3] ?? null],
            // 31/07/2026 (day first, as in Kenya)
            '/\b(\d{1,2})[\/.](\d{1,2})[\/.]((?:20)?\d{2})\b/' => fn ($x) => [$x[1], $x[2], $x[3]],
        ];

        $best = null;
        foreach ($patterns as $pattern => $parts) {
            if (preg_match($pattern, $text, $x, PREG_OFFSET_CAPTURE)) {
                $values = array_map(fn ($g) => is_array($g) ? $g[0] : $g, $x);
                $offset = $x[0][1];
                $date = $this->toDate(...$parts($values), today: $today);
                if ($date && ($best === null || $offset < $best[0])) {
                    $best = [$offset, $date];
                }
            }
        }

        return $best[1] ?? null;
    }

    private function toDate(string $day, string $month, ?string $year, CarbonImmutable $today): ?string
    {
        $monthNumber = ctype_digit($month) ? (int) $month : (int) date('n', strtotime("1 {$month} 2000"));
        $day = (int) $day;
        if ($monthNumber < 1 || $monthNumber > 12 || $day < 1 || $day > 31) {
            return null;
        }

        if ($year === null || $year === '') {
            // No year: the next time that day comes round.
            $candidate = $today->setDate($today->year, $monthNumber, 1);
            if ($day > $candidate->daysInMonth) {
                return null;
            }
            $candidate = $candidate->setDay($day);

            return ($candidate->lt($today) ? $candidate->addYear() : $candidate)->toDateString();
        }

        $year = strlen($year) === 2 ? 2000 + (int) $year : (int) $year;
        if (! checkdate($monthNumber, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $monthNumber, $day);
    }

    private function timePattern(): string
    {
        return '(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm|a\.m\.|p\.m\.|hrs|h)?';
    }

    /** The first time of day in the text, as H:i: "6pm", "6:30 PM", "18:00", "18.00 hrs". */
    public function firstTime(string $text): ?string
    {
        if (preg_match_all('/(?<![\d:\/.\-])(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm|a\.m\.|p\.m\.|hrs|h)\b|(?<![\d:\/.\-])(\d{1,2})[:](\d{2})(?![\d:\/])/i', $text, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $time = ($m[1] ?? '') !== ''
                    ? $this->toTime($m[1], $m[2] ?? null, $m[3] ?? null)
                    : $this->toTime($m[4], $m[5], null);
                if ($time) {
                    return $time;
                }
            }
        }

        return null;
    }

    private function toTime(string $hour, ?string $minute, ?string $suffix): ?string
    {
        $h = (int) $hour;
        $min = (int) ($minute ?: 0);
        $suffix = strtolower(str_replace('.', '', (string) $suffix));
        if ($suffix === 'pm' && $h < 12) {
            $h += 12;
        } elseif ($suffix === 'am' && $h === 12) {
            $h = 0;
        } elseif (in_array($suffix, ['', 'hrs', 'h'], true) && $minute === null && $suffix === '') {
            return null; // a bare number isn't a time
        }

        return $h <= 23 && $min <= 59 ? sprintf('%02d:%02d', $h, $min) : null;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return array<int, string> */
    private function sentences(string $text): array
    {
        $flat = preg_replace('/[ \t]+/', ' ', $text);
        // A line break ends a sentence in a letter's layout as much as a full stop.
        $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z])|\R{1,}/', $flat);

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => mb_strlen($s) >= 8));
    }

    private function tidy(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** The same thing found twice (on two lines, by two rules) is one suggestion. */
    private function unique(array $found): array
    {
        $seen = [];

        return array_values(array_filter($found, function ($s) use (&$seen) {
            $key = $s['kind'] . '|' . $s['due_on'] . '|' . strtolower($s['title']);
            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));
    }
}
