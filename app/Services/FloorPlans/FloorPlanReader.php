<?php

namespace App\Services\FloorPlans;

use App\Services\Claude\Claude;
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

        Then list every door and window drawn on the plan's walls (a door is usually a gap with
        a swing arc; a window a thin double or triple line within a wall). For each one give:
        - kind: "door" or "window".
        - x and y: the middle of the opening, on the wall, as fractions of the image as above.
        - width_m: its width in metres when the plan writes it; otherwise null.

        Leave out furniture, dimension lines, the title block and anything outside the building's
        plot. If the image is not a floor plan, return no rooms and no openings.
        TXT;

    public function __construct(private ?Claude $claude = null)
    {
        $this->claude ??= new Claude;
    }

    public function available(): bool
    {
        return $this->claude->available();
    }

    /**
     * @return list<array{name: string, area_m2: float|null, outline: list<array{0: float, 1: float}>}>
     */
    public function read(string $image, string $mediaType): array
    {
        return $this->readPlan($image, $mediaType)['rooms'];
    }

    /**
     * The rooms and the doors and windows.
     *
     * @return array{rooms: list<array<string, mixed>>, openings: list<array{kind: string, at: array{0: float, 1: float}, width_m: float|null}>}
     */
    public function readPlan(string $image, string $mediaType): array
    {
        if (! $this->available()) {
            throw new RuntimeException('Reading plans needs an Anthropic API key on the server (ANTHROPIC_API_KEY).');
        }

        $data = $this->claude->askAboutImage($image, $mediaType, self::PROMPT, self::schema());
        if (! is_array($data['rooms'] ?? null)) {
            throw new RuntimeException("Claude's answer couldn't be read. Try again, or draw the rooms by hand.");
        }

        return ['rooms' => self::clean($data['rooms']), 'openings' => self::cleanOpenings($data['openings'] ?? [])];
    }

    /** Doors and windows with a kind and a point inside the image; a width only when sensible. */
    public static function cleanOpenings(array $openings): array
    {
        $clamp = fn ($v) => round(min(1, max(0, (float) $v)), 4);
        $out = [];
        foreach (array_slice($openings, 0, 400) as $o) {
            if (! in_array($o['kind'] ?? null, ['door', 'window'], true) || ! isset($o['x'], $o['y'])) {
                continue;
            }
            $width = $o['width_m'] ?? null;
            $out[] = [
                'kind' => $o['kind'],
                'at' => [$clamp($o['x']), $clamp($o['y'])],
                'width_m' => is_numeric($width) && $width >= 0.3 && $width <= 6 ? round((float) $width, 2) : null,
            ];
        }

        return $out;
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
                'openings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['door', 'window']],
                            'x' => ['type' => 'number'],
                            'y' => ['type' => 'number'],
                            'width_m' => ['anyOf' => [['type' => 'number'], ['type' => 'null']]],
                        ],
                        'required' => ['kind', 'x', 'y', 'width_m'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['rooms', 'openings'],
            'additionalProperties' => false,
        ];
    }
}
