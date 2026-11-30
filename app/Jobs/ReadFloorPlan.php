<?php

namespace App\Jobs;

use App\Models\FloorPlan;
use App\Services\FloorPlans\FloorPlanReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads a floor plan's rooms, doors and windows with Claude, replacing them
 * with what was read. A room whose name matches one of the project's zones is put in it.
 */
class ReadFloorPlan implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public FloorPlan $plan)
    {
    }

    public function handle(FloorPlanReader $reader): void
    {
        $plan = $this->plan;
        $file = $plan->imageFile();

        try {
            if (! $file) {
                throw new \RuntimeException('The plan has no image to read.');
            }
            $read = $reader->readPlan(file_get_contents($file[0]), $file[1]);
            $rooms = $read['rooms'];
        } catch (Throwable $e) {
            $plan->update(['read_status' => 'failed', 'read_error' => $e->getMessage()]);

            return;
        }

        $zones = $plan->project->zones()->get(['id', 'name'])
            ->mapWithKeys(fn ($zone) => [mb_strtolower(trim($zone->name)) => $zone->id]);

        $plan->update([
            'rooms' => array_map(fn (array $room) => [
                'key' => (string) Str::ulid(),
                'name' => $room['name'],
                'zone_id' => $zones[mb_strtolower($room['name'])] ?? null,
                'area_m2' => $room['area_m2'],
                'outline' => $room['outline'],
            ], $rooms),
            'openings' => array_map(fn (array $o) => ['key' => (string) Str::ulid(), ...$o], $read['openings'] ?? []),
            'read_status' => 'read',
            'read_error' => null,
            'read_at' => now(),
        ]);
    }
}
