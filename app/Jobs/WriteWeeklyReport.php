<?php

namespace App\Jobs;

use App\Models\WeeklyReport;
use App\Services\Reports\WeeklyReports;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Claude writes a weekly report up from its facts. */
class WriteWeeklyReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public WeeklyReport $report)
    {
    }

    public function handle(WeeklyReports $reports): void
    {
        $reports->writeUp($this->report);
    }
}
