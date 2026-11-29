<?php

namespace App\Services\Checkpoints;

use App\Models\MilestoneCheckpoint;
use App\Services\Claude\Claude;
use RuntimeException;

/**
 * Claude looks at a checkpoint's photo against what the checkpoint asks
 * ("three sockets on this wall?") and says whether it looks right, raises a
 * doubt, or can't tell from the photo. It helps the person signing off; it
 * never signs off itself.
 */
class CheckpointPhotoChecker
{
    public const VERDICTS = ['looks_right', 'doubt', 'cannot_tell'];

    public function __construct(private ?Claude $claude = null)
    {
        $this->claude ??= new Claude;
    }

    public function available(): bool
    {
        return $this->claude->available();
    }

    /** @return array{verdict: string, note: string} */
    public function check(MilestoneCheckpoint $checkpoint, string $image, string $mediaType): array
    {
        $data = $this->claude->askAboutImage($image, $mediaType, self::prompt($checkpoint), self::schema(), 'medium');

        $verdict = in_array($data['verdict'] ?? null, self::VERDICTS, true) ? $data['verdict'] : null;
        $note = trim((string) ($data['explanation'] ?? ''));
        if (! $verdict || $note === '') {
            throw new RuntimeException("Claude's answer couldn't be read. Try again.");
        }

        return ['verdict' => $verdict, 'note' => mb_substr($note, 0, 600)];
    }

    public static function prompt(MilestoneCheckpoint $checkpoint): string
    {
        $lines = [
            'This photo was taken on a building site as evidence for a checkpoint: something that must be true before a stage of work counts as done.',
            '',
            "The checkpoint: \"{$checkpoint->title}\"",
        ];
        if ($checkpoint->expected_mm !== null) {
            $tolerance = $checkpoint->tolerance_mm ?? MilestoneCheckpoint::DEFAULT_TOLERANCE_MM;
            $lines[] = "The drawing gives {$checkpoint->expected_mm} mm (within {$tolerance} mm).";
        }
        if ($checkpoint->measured_mm !== null) {
            $lines[] = "The team measured {$checkpoint->measured_mm} mm.";
        }
        if ($checkpoint->note) {
            $lines[] = "The team's note: \"{$checkpoint->note}\"";
        }
        $lines[] = '';
        $lines[] = 'Say whether the photo shows the checkpoint met:';
        $lines[] = '- looks_right: the photo shows what the checkpoint asks for, and nothing in it contradicts it.';
        $lines[] = '- doubt: something in the photo seems not to match (a missing item, the wrong count, a position or level that looks off, a measurement that disagrees).';
        $lines[] = '- cannot_tell: the photo doesn\'t show enough to judge (wrong area, too dark, too far, a measurement that can\'t be read from a photo).';
        $lines[] = 'Measurements in millimetres usually can\'t be confirmed from a photo: judge only what is visible, and say so.';
        $lines[] = 'In explanation, one or two plain sentences for the homeowner about what you see and why. Don\'t claim certainty you don\'t have.';

        return implode("\n", $lines);
    }

    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'verdict' => ['type' => 'string', 'enum' => self::VERDICTS],
                'explanation' => ['type' => 'string'],
            ],
            'required' => ['verdict', 'explanation'],
            'additionalProperties' => false,
        ];
    }
}
