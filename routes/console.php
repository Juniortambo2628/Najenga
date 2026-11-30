<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Expired login codes, versions older than Revision::KEEP_DAYS (180 days), and
// records 30 days in the trash, deleted for good with their files.
Schedule::command('model:prune', ['--model' => [
    \Okjt\Kit\Auth\LoginCode::class,
    \App\Models\Revision::class,
    \App\Models\Project::class,
    \App\Models\Expense::class,
    \App\Models\Receipt::class,
    \App\Models\Document::class,
    \App\Models\Photo::class,
    \App\Models\ProjectTimeline::class,
]])->daily();

// Weekly WhatsApp digest — Mondays at 08:00 UTC (11:00 EAT).
Schedule::command('whatsapp:send-weekly-digest')
    ->weeklyOn(1, '08:00')
    ->onOneServer()
    ->withoutOverlapping();

// Last week's report for projects that send theirs by themselves: Mondays
// before the working day starts where people are.
Schedule::command('reports:send-weekly')
    ->weeklyOn(1, '06:47')
    ->timezone(config('app.display_timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// Reminders before meetings, site visits, flights and timed to-dos.
Schedule::command('reminders:send')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Each person's day, by email: 06:30 where people are (APP_DISPLAY_TIMEZONE).
Schedule::command('digest:daily')
    ->dailyAt('06:30')
    ->timezone(config('app.display_timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// What people changed in their Google "Najenga" calendars, brought back.
Schedule::command('google-calendar:pull')
    ->everyTenMinutes()
    ->onOneServer()
    ->withoutOverlapping();
