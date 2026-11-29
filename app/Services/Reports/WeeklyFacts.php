<?php

namespace App\Services\Reports;

use App\Models\Expense;
use App\Models\MilestoneCheckpoint;
use App\Models\Photo;
use App\Models\PlanPin;
use App\Models\Project;
use App\Models\ProjectTimeline;
use Carbon\CarbonImmutable;

/**
 * What happened on a project in one week, zone by zone, worked out from the
 * records alone (docs/plan-drawings.md, step 4.3): spending, photos,
 * checkpoints done and signed off (and any measured outside tolerance),
 * milestones finished and coming up, issues pinned and resolved.
 */
class WeeklyFacts
{
    /** Monday of the week a day falls in. */
    public static function weekStart(?string $day = null): CarbonImmutable
    {
        return CarbonImmutable::parse($day ?? now(config('app.display_timezone'))->toDateString())->startOfWeek(CarbonImmutable::MONDAY);
    }

    /** @return array<string, mixed> */
    public static function for(Project $project, CarbonImmutable $start): array
    {
        $end = $start->addDays(6);
        $from = $start->toDateString();
        $to = $end->toDateString();
        $nextFrom = $end->addDay()->toDateString();
        $nextTo = $end->addDays(7)->toDateString();
        $currency = $project->currency ?? 'KES';

        $zones = $project->zones()->get(['id', 'name']);
        $buckets = $zones->map(fn ($z) => ['key' => (string) $z->id, 'zone_id' => $z->id, 'name' => $z->name])->all();
        $buckets[] = ['key' => 'none', 'zone_id' => null, 'name' => 'Not in a zone'];

        $expenses = Expense::where('project_id', $project->id)->whereBetween('expense_date', [$from, $to])->get(['id', 'zone_id', 'title', 'amount']);
        $photos = Photo::where('project_id', $project->id)->whereBetween('photo_date', [$from, $to])->get(['id', 'zone_id']);
        $milestones = ProjectTimeline::where('project_id', $project->id)->get(['id', 'zone_id', 'title', 'status', 'start_date', 'end_date']);
        $checkpoints = MilestoneCheckpoint::whereIn('project_timeline_id', $milestones->pluck('id'))->get();
        $milestoneZone = $milestones->pluck('zone_id', 'id');
        $pins = PlanPin::whereHas('plan', fn ($q) => $q->where('project_id', $project->id))->with('task')->get();

        $inWeek = fn ($at) => $at && $at->toDateString() >= $from && $at->toDateString() <= $to;

        $zoneFacts = [];
        foreach ($buckets as $b) {
            $mine = fn ($zoneId) => (string) ($zoneId ?? 'none') === $b['key'];
            $zoneExpenses = $expenses->filter(fn ($e) => $mine($e->zone_id));
            $zoneCheckpoints = $checkpoints->filter(fn ($c) => $mine($milestoneZone[$c->project_timeline_id] ?? null));
            $zoneMilestones = $milestones->filter(fn ($m) => $mine($m->zone_id));
            $zonePins = $pins->filter(fn ($p) => $mine($p->zone_id));

            $facts = [
                'zone_id' => $b['zone_id'],
                'key' => $b['key'],
                'name' => $b['name'],
                'spent' => round((float) $zoneExpenses->sum('amount'), 2),
                'expenses' => $zoneExpenses->count(),
                'biggest_expenses' => $zoneExpenses->sortByDesc('amount')->take(3)->map(fn ($e) => ['title' => $e->title, 'amount' => (float) $e->amount])->values()->all(),
                'photos' => $photos->filter(fn ($p) => $mine($p->zone_id))->count(),
                'checkpoints_done' => $zoneCheckpoints->filter(fn ($c) => $inWeek($c->done_at))->pluck('title')->values()->all(),
                'checkpoints_signed_off' => $zoneCheckpoints->filter(fn ($c) => $inWeek($c->signed_off_at))->pluck('title')->values()->all(),
                'out_of_tolerance' => $zoneCheckpoints->filter(fn ($c) => $inWeek($c->done_at) && $c->outOfTolerance())
                    ->map(fn ($c) => ['title' => $c->title, 'off_mm' => abs($c->deviationMm()), 'tolerance_mm' => $c->tolerance_mm ?? MilestoneCheckpoint::DEFAULT_TOLERANCE_MM])->values()->all(),
                'checkpoints_waiting' => $zoneCheckpoints->filter(fn ($c) => $c->done_at && ! $c->signed_off_at)->count(),
                'milestones_finished' => $zoneMilestones->filter(fn ($m) => $m->status === 'completed' && $m->end_date && $m->end_date->toDateString() >= $from && $m->end_date->toDateString() <= $to)->pluck('title')->values()->all(),
                'milestones_next_week' => $zoneMilestones->filter(fn ($m) => $m->status !== 'completed' && (($m->start_date && $m->start_date->toDateString() >= $nextFrom && $m->start_date->toDateString() <= $nextTo) || ($m->end_date && $m->end_date->toDateString() >= $nextFrom && $m->end_date->toDateString() <= $nextTo)))->pluck('title')->values()->all(),
                'issues_pinned' => $zonePins->filter(fn ($p) => $p->kind === 'issue' && $inWeek($p->created_at))->map(fn ($p) => $p->body)->values()->all(),
                'issues_resolved' => $zonePins->filter(fn ($p) => $p->kind === 'issue' && $p->isResolved() && ($inWeek($p->resolved_at) || $inWeek($p->task?->completed_at)))->count(),
                'issues_open' => $zonePins->filter(fn ($p) => $p->kind === 'issue' && ! $p->isResolved())->count(),
            ];
            $facts['quiet'] = ! $facts['expenses'] && ! $facts['photos'] && ! $facts['checkpoints_done'] && ! $facts['checkpoints_signed_off']
                && ! $facts['milestones_finished'] && ! $facts['issues_pinned'] && ! $facts['issues_resolved'];
            $zoneFacts[] = $facts;
        }

        // A zone-less bucket with nothing in it isn't worth a section.
        $zoneFacts = array_values(array_filter($zoneFacts, fn ($z) => $z['key'] !== 'none' || ! $z['quiet'] || $z['issues_open'] || $z['milestones_next_week']));

        return [
            'project' => ['id' => $project->id, 'name' => $project->name, 'currency' => $currency],
            'week' => ['start' => $from, 'end' => $to],
            'totals' => [
                'spent' => round((float) $expenses->sum('amount'), 2),
                'expenses' => $expenses->count(),
                'photos' => $photos->count(),
                'checkpoints_signed_off' => array_sum(array_map(fn ($z) => count($z['checkpoints_signed_off']), $zoneFacts)),
                'issues_open' => array_sum(array_map(fn ($z) => $z['issues_open'], $zoneFacts)),
                'out_of_tolerance' => array_sum(array_map(fn ($z) => count($z['out_of_tolerance']), $zoneFacts)),
                'budget' => $project->budget !== null ? (float) $project->budget : null,
                'spent_to_date' => round((float) Expense::where('project_id', $project->id)->sum('amount'), 2),
            ],
            'zones' => $zoneFacts,
        ];
    }
}
