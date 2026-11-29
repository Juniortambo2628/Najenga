<?php

namespace App\Services\FloorPlans;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;
use RuntimeException;

/**
 * Reads a floor plan image into rooms with Claude: each room's name, its
 * outline as corners from 0 to 1 across and down the image, and its area when
 * the plan states one. The result is a first draft people correct.
 */
class FloorPlanReader
{
    private const PROMPT = <<<'TXT'
        This is an architectural floor plan: a drawing, a PDF page, or a photo of a paper plan.

        List every room and outdoor area drawn on it (bedrooms, kitchen, bathrooms, corridors,
        stores, verandas, courtyards, gardens). For each one give:
        - name: its label on the plan, in the plan's own words ("Bed 2", "Kitchen"). If it has
          no label, a short plain name for what it is ("Corridor", "Store").
        - outline: its corners, in order around the room, along the inside of its walls. Each
          corner is x and y as fractions of the image: x from 0 (left edge) to 1 (right edge),
          y from 0 (top edge) to 1 (bottom edge). A rectangular room has 4 corners.
        - area_m2: its floor area in square metres when the plan writes it or writes both
          dimensions; otherwise null. Don't estimate one from the drawing.

        Leave out walls, doors, furniture, dimension lines, the title block and anything outside
        the building's plot. If the image is not a floor plan, return no rooms.
        TXT;

    public function available(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * @return list<array{name: string, area_m2: float|null, outline: list<array{0: float, 1: float}>}>
     */
    public function read(string $image, string $mediaType): array
    {
        if (! $this->available()) {
            throw new RuntimeException('Reading plans needs an Anthropic API key on the server (ANTHROPIC_API_KEY).');
        }

        $client = new Client(apiKey: config('services.anthropic.key'));

        try {
            $message = $client->beta->messages->create(
                model: config('services.anthropic.model'),
                maxTokens: 16000,
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
                outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => self::schema()]],
                messages: [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mediaType, 'data' => base64_encode($image)]],
                        ['type' => 'text', 'text' => self::PROMPT],
                    ],
                ]],
            );
        } catch (RateLimitException) {
            throw new RuntimeException('Claude is busy right now. Try again in a minute.');
        } catch (APIStatusException $e) {
            throw new RuntimeException("Claude couldn't read the plan ({$e->getMessage()}).");
        } catch (APIConnectionException) {
            throw new RuntimeException("Couldn't reach Claude. Try again in a minute.");
        }

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Claude declined to read this image.');
        }

        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text;
            }
        }
        $data = $json !== null ? json_decode($json, true) : null;
        if (! is_array($data) || ! is_array($data['rooms'] ?? null)) {
            throw new RuntimeException("Claude's answer couldn't be read. Try again, or draw the rooms by hand.");
        }

        return self::clean($data['rooms']);
    }

    /** Rooms with a name and at least three corners, each corner kept inside the image. */
    public static function clean(array $rooms): array
    {
        $clamp = fn ($v) => round(min(1, max(0, (float) $v)), 4);
        $out = [];
        foreach ($rooms as $room) {
            $outline = [];
            foreach ($room['outline'] ?? [] as $point) {
                if (isset($point['x'], $point['y'])) {
                    $outline[] = [$clamp($point['x']), $clamp($point['y'])];
                } elseif (is_array($point) && count($point) >= 2) {
                    $outline[] = [$clamp($point[0]), $clamp($point[1])];
                }
            }
            $name = trim((string) ($room['name'] ?? ''));
            if ($name === '' || count($outline) < 3) {
                continue;
            }
            $area = $room['area_m2'] ?? null;
            $out[] = [
                'name' => mb_substr($name, 0, 80),
                'area_m2' => is_numeric($area) && $area > 0 ? round((float) $area, 2) : null,
                'outline' => $outline,
            ];
        }

        return $out;
    }

    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'rooms' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'area_m2' => ['anyOf' => [['type' => 'number'], ['type' => 'null']]],
                            'outline' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number']],
                                    'required' => ['x', 'y'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['name', 'area_m2', 'outline'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['rooms'],
            'additionalProperties' => false,
        ];
    }
}
