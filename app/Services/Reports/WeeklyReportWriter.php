<?php

namespace App\Services\Reports;

use App\Services\Claude\Claude;
use RuntimeException;

/**
 * Claude writes the week up for the homeowner from the facts alone: a short
 * overall paragraph and a few sentences per zone. It adds nothing the facts
 * don't say.
 */
class WeeklyReportWriter
{
    public function __construct(private ?Claude $claude = null)
    {
        $this->claude ??= new Claude;
    }

    public function available(): bool
    {
        return $this->claude->available();
    }

    /** @return array{overall: string, zones: array<string, string>} */
    public function write(array $facts): array
    {
        $data = $this->claude->ask(self::prompt($facts), self::schema(), 'medium');

        $overall = trim((string) ($data['overall'] ?? ''));
        if ($overall === '') {
            throw new RuntimeException("Claude's write-up couldn't be read. Try again.");
        }
        $keys = array_column($facts['zones'], 'key');
        $zones = [];
        foreach ($data['zones'] ?? [] as $zone) {
            $key = (string) ($zone['key'] ?? '');
            $text = trim((string) ($zone['text'] ?? ''));
            if (in_array($key, $keys, true) && $text !== '') {
                $zones[$key] = mb_substr($text, 0, 1200);
            }
        }

        return ['overall' => mb_substr($overall, 0, 1500), 'zones' => $zones];
    }

    public static function prompt(array $facts): string
    {
        $json = json_encode($facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        return <<<TXT
            You write the weekly progress report a homeowner reads about their building project. Below are the facts for the week of {$facts['week']['start']} to {$facts['week']['end']}, worked out from the project's records, zone by zone (a zone is a part of the house: Kitchen, Garden). Money is in {$facts['project']['currency']}.

            Write:
            - overall: 2 to 4 sentences on the week as a whole: what moved forward, what was spent, and anything needing the homeowner's attention (checkpoints waiting for their sign-off, measurements outside tolerance, open issues). Plain, warm, direct.
            - zones: for each zone in the facts (use its key), 1 to 3 sentences. For a quiet zone, say so in a few words, and mention what is coming up next week if anything.

            Use only the facts given. Don't guess at causes, quality or dates not in them, and don't invent people. Write amounts with the currency and thousands separators. No headings, lists or markdown.

            Facts:
            {$json}
            TXT;
    }

    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'overall' => ['type' => 'string'],
                'zones' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['key' => ['type' => 'string'], 'text' => ['type' => 'string']],
                        'required' => ['key', 'text'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['overall', 'zones'],
            'additionalProperties' => false,
        ];
    }
}
