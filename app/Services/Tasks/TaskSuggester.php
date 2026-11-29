<?php

namespace App\Services\Tasks;

use App\Models\TaskSuggestion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Keeps what TaskDetector found as suggestions waiting for someone: once
 * each (the same upload read twice suggests nothing new), and never for a
 * day already gone.
 */
class TaskSuggester
{
    public function __construct(protected TaskDetector $detector = new TaskDetector())
    {
    }

    /**
     * @param  array<string, mixed>  $reading  what ReceiptReader made of it (kind, document)
     * @return Collection<int, TaskSuggestion> the suggestions waiting from this upload
     */
    public function suggest(string $text, array $reading, User $user, ?int $projectId, ?Model $source = null, ?string $label = null): Collection
    {
        $today = CarbonImmutable::now(config('app.display_timezone'))->startOfDay();

        return collect($this->detector->detect($text, $reading, $today))
            ->filter(fn (array $s) => ! $s['due_on'] || $s['due_on'] >= $today->toDateString())
            ->map(function (array $s) use ($user, $projectId, $source, $label) {
                $fingerprint = sha1(implode('|', [$s['kind'], $s['due_on'], $s['due_time'], mb_strtolower($s['title'])]));

                return TaskSuggestion::firstOrCreate(
                    ['user_id' => $user->id, 'fingerprint' => $fingerprint],
                    [
                        'project_id' => $projectId,
                        'status' => 'pending',
                        'kind' => $s['kind'],
                        'title' => mb_substr($s['title'], 0, 191),
                        'notes' => $s['notes'],
                        'due_on' => $s['due_on'],
                        'due_time' => $s['due_time'],
                        'as_event' => $s['as_event'],
                        'location' => $s['location'] ? mb_substr($s['location'], 0, 191) : null,
                        'sourceable_type' => $source?->getMorphClass(),
                        'sourceable_id' => $source?->getKey(),
                        'source_label' => $label ? mb_substr($label, 0, 191) : null,
                    ],
                );
            })
            ->filter(fn (TaskSuggestion $s) => $s->status === 'pending')
            ->values();
    }
}
