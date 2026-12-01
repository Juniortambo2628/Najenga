<?php

namespace Tests\Unit;

use App\Services\Tasks\TaskDetector;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaskDetectorTest extends TestCase
{
    private TaskDetector $detector;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->detector = new TaskDetector();
        $this->today = CarbonImmutable::parse('2026-07-01');
    }

    public function test_each_flight_on_a_ticket_with_its_departure_time(): void
    {
        $ticket = <<<'TXT'
        Kenya Airways e-Ticket Itinerary
        Booking Reference: X7K2PQ
        Friday 31 July 2026
        Flight KQ 610  NBO - MBA  Departs 18:00  Arrives 19:05
        Sunday 2 August 2026
        Flight KQ 613  MBA - NBO  Departs 07:30  Arrives 08:35
        Payment Date Thursday 2 July 2026
        Total Paid: KES 35,100
        TXT;

        $found = $this->detector->detect($ticket, ['kind' => 'flight'], $this->today);

        $this->assertCount(2, $found);
        $this->assertSame('Flight KQ 610 NBO → MBA', $found[0]['title']);
        $this->assertSame('2026-07-31', $found[0]['due_on']);
        $this->assertSame('18:00', $found[0]['due_time']);
        $this->assertTrue($found[0]['as_event']);
        $this->assertStringContainsString('X7K2PQ', $found[0]['notes']);
        $this->assertSame(['2026-08-02', '07:30'], [$found[1]['due_on'], $found[1]['due_time']]);
    }

    public function test_a_ticket_laid_out_in_columns_with_blank_lines(): void
    {
        // As the Jambojet itinerary PDF reads: the flight number six lines
        // below its date, past blank lines; the airports in columns.
        $ticket = <<<'TXT'
        Your trip to Kisumu is confirmed!
        Booking Reference / PNR X68FYC

           Nairobi (JKIA) to Kisumu
          Wednesday 02, December 2026

          14:00                                                    15:00
          NBO                                      1h                                          KIS
           1D                                    Non-stop                                            -
          Smart
                                                Flight : JM8654


           Kisumu to Nairobi (JKIA)
          Friday 04, December 2026

          19:35                                                    20:35
          KIS                                      1h                                      NBO
           -                                     Non-stop                                        1D
          Smart
                                                Flight : JM8679

           Summary
           Outbound: NBO - KIS                                                   KES 24,800
        Payment Date Saturday28 November 2026
        TXT;

        $found = $this->detector->detect($ticket, ['kind' => 'flight'], CarbonImmutable::parse('2026-12-01'));

        $this->assertSame([
            ['Flight JM 8654 NBO → KIS', '2026-12-02', '14:00'],
            ['Flight JM 8679 KIS → NBO', '2026-12-04', '19:35'],
        ], array_map(fn ($f) => [$f['title'], $f['due_on'], $f['due_time']], $found));
        $this->assertStringContainsString('X68FYC', $found[0]['notes']);
    }

    public function test_a_ticket_as_the_servers_pdf_reader_gives_it(): void
    {
        // The Jambojet itinerary as production's PDF reader returned it
        // (receipt 39): spaces squeezed out, each value on a line of its own.
        $ticket = <<<'TXT'
        Purchase confirmation
        Thank you for travelling with Jambojet
        Your trip to Kisumu is confirmed!
        Booking Reference / PNRX68FYC
        11/28/26, 8:22 PM       Jambojet.com - Itinerary

        Summary
        Outbound:NBO - KIS
        2 x Fare
        2 x 23kg Baggage
        Return:KIS - NBO
        2 x Fare
        Wednesday02,December2026
        1D
        1h
        -
        Smart
        Flight :JM8654
        Nairobi (JKIA)toKisumu
        NBO
        14:00
        Non-stop
        15:00
        KIS
        Friday04,December2026
        -
        1h
        1D
        Smart
        Flight :JM8679
        KisumutoNairobi (JKIA)
        KIS
        19:35
        Non-stop
        20:35
        NBO
        KES24,800
        KES12,400
        KES29,800
        TXT;

        $found = $this->detector->detect($ticket, ['kind' => 'flight'], CarbonImmutable::parse('2026-12-01'));

        $this->assertSame([
            ['Flight JM 8654 NBO → KIS', '2026-12-02', '14:00'],
            ['Flight JM 8679 KIS → NBO', '2026-12-04', '19:35'],
        ], array_map(fn ($f) => [$f['title'], $f['due_on'], $f['due_time']], $found));
        $this->assertStringContainsString('Booking reference X68FYC', $found[0]['notes']);
    }

    public function test_a_flight_written_with_pm_and_no_year(): void
    {
        $found = $this->detector->detect("Jambojet booking ref ABC123\nJM 8701 NBO to KIS on 31st July at 6pm", ['kind' => 'flight'], $this->today);

        $this->assertSame([['2026-07-31', '18:00']], array_map(fn ($f) => [$f['due_on'], $f['due_time']], $found));
    }

    public function test_a_quotation_asks_for_a_decision_by_its_last_day(): void
    {
        $found = $this->detector->detect('', ['kind' => 'quote', 'document' => [
            'type' => 'quote', 'number' => 'Q-104', 'issuer' => 'Bamburi Cement', 'valid_until' => '2026-07-15', 'total' => 125000, 'currency' => 'KES',
        ]], $this->today);

        $this->assertSame('Decide on the quotation from Bamburi Cement', $found[0]['title']);
        $this->assertSame('2026-07-15', $found[0]['due_on']);
        $this->assertFalse($found[0]['as_event']);
        $this->assertStringContainsString('125,000.00', $found[0]['notes']);
    }

    public function test_an_unpaid_invoice_is_a_payment_to_make_by_its_due_date(): void
    {
        $found = $this->detector->detect('', ['kind' => 'invoice', 'document' => [
            'type' => 'invoice', 'number' => 'INV-66', 'issuer' => 'Kisumu Hardware', 'due_date' => '2026-07-20', 'total' => 50000, 'balance' => 20000,
        ]], $this->today);

        $this->assertSame('Pay invoice INV-66 from Kisumu Hardware', $found[0]['title']);
        $this->assertSame('2026-07-20', $found[0]['due_on']);
        $this->assertStringContainsString('20,000.00', $found[0]['notes']);
    }

    public function test_a_meeting_in_a_letter(): void
    {
        $letter = "Dear Client,\nThe structural engineer will hold a site meeting at the Karen site on Tuesday 14th July 2026 at 10:30 am. Please attend.";

        $found = $this->detector->detect($letter, ['kind' => 'unknown'], $this->today);

        $this->assertCount(1, $found);
        $this->assertSame('meeting', $found[0]['kind']);
        $this->assertSame('Site meeting at Karen site', $found[0]['title']);
        $this->assertSame(['2026-07-14', '10:30'], [$found[0]['due_on'], $found[0]['due_time']]);
        $this->assertSame('Karen site', $found[0]['location']);
    }

    public function test_a_deadline(): void
    {
        $found = $this->detector->detect('Please submit the signed bill of quantities by 31/07/2026.', [], $this->today);

        $this->assertSame('deadline', $found[0]['kind']);
        $this->assertSame('Submit the signed bill of quantities', $found[0]['title']);
        $this->assertSame('2026-07-31', $found[0]['due_on']);
    }

    public function test_nothing_in_a_payment_message(): void
    {
        $this->assertSame([], $this->detector->detect('QA1B23CDEF Confirmed. Ksh18,400.00 paid to KISUMU HARDWARE on 1/11/26 at 1:38 PM', ['kind' => 'payments'], $this->today));
    }

    #[DataProvider('dates')]
    public function test_dates_as_people_write_them(string $text, ?string $expected): void
    {
        $this->assertSame($expected, $this->detector->firstDate($text, $this->today));
    }

    public static function dates(): array
    {
        return [
            'ordinal and month' => ['on 31st July 2026', '2026-07-31'],
            'month first' => ['July 31, 2026', '2026-07-31'],
            'no year, still to come' => ['on 3 August', '2026-08-03'],
            'no year, already gone' => ['on 3 June', '2027-06-03'],
            'day first numbers' => ['by 05/08/2026', '2026-08-05'],
            'iso' => ['2026-09-01', '2026-09-01'],
            'a time after the month is not a year' => ['31 July 18:00', '2026-07-31'],
            'a month and year is no day' => ['June 2026', null],
            'not a date' => ['Plot 12 Mombasa Road', null],
        ];
    }

    #[DataProvider('times')]
    public function test_times_as_people_write_them(string $text, ?string $expected): void
    {
        $this->assertSame($expected, $this->detector->firstTime($text));
    }

    public static function times(): array
    {
        return [
            ['at 6pm', '18:00'],
            ['at 6:30 PM', '18:30'],
            ['18:00', '18:00'],
            ['10.30 am', '10:30'],
            ['12 am', '00:00'],
            ['18.00 hrs', '18:00'],
            ['Plot 12', null],
            ['on 31/07/2026', null],
        ];
    }
}
