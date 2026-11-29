<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;
use App\Notifications\MentionedNotification;
use Illuminate\Support\Str;

/**
 * @mentions as the comment box writes them (react-mentions: "@[Jane Doe](12)"):
 * who they name, the text as people read it, and telling the people named.
 */
class Mentions
{
    private const PATTERN = '/@\[([^\]]+)\]\((\d+)\)/';

    /** @return array<int, int> the ids mentioned, each once */
    public static function ids(?string $text): array
    {
        preg_match_all(self::PATTERN, (string) $text, $m);

        return array_values(array_unique(array_map('intval', $m[2] ?? [])));
    }

    /** "@[Jane Doe](12) can you check" → "@Jane Doe can you check" */
    public static function plain(?string $text): string
    {
        return preg_replace(self::PATTERN, '@$1', (string) $text);
    }

    /**
     * Notify the project's people mentioned in the text (not the writer, and
     * only those mentioned for the first time when $before is given).
     */
    public static function notify(?string $text, ?Project $project, User $by, string $where, string $url, ?string $before = null): void
    {
        $ids = array_diff(self::ids($text), self::ids($before), [$by->id]);
        if ($ids === [] || ! $project) {
            return;
        }

        $excerpt = Str::limit(self::plain($text), 200);
        $project->members()
            ->whereIn('id', $ids)
            ->each(fn (User $person) => $person->notify(new MentionedNotification($by, $where, $excerpt, $url)));
    }
}
