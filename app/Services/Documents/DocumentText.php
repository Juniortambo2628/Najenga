<?php

namespace App\Services\Documents;

use App\Services\OcrService;
use Carbon\CarbonImmutable;

/**
 * The text of an uploaded document, whatever it is: a PDF or a photo (OCR),
 * a Word document (.docx), a spreadsheet (.xlsx), or plain text (.txt, .csv).
 * The old binary Word and Excel formats (.doc, .xls) aren't read.
 *
 * A spreadsheet comes out one row per line, its cells joined by " | ", with
 * dates and times as people write them (Excel keeps them as numbers).
 */
class DocumentText
{
    private const WORD = ['docx'];

    private const SHEET = ['xlsx'];

    private const PLAIN = ['txt', 'csv'];

    private const OCR = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic'];

    /** Excel's built-in number formats that are dates or times. */
    private const DATE_FORMATS = [14, 15, 16, 17, 22, 27, 30, 36, 45, 46, 47, 50, 57];

    private const TIME_FORMATS = [18, 19, 20, 21, 45, 46, 47];

    public function __construct(protected OcrService $ocr)
    {
    }

    /** Whether a file with this type or name can be read. */
    public static function readable(?string $mime, ?string $name = null): bool
    {
        $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));

        return in_array($ext, [...self::WORD, ...self::SHEET, ...self::PLAIN, ...self::OCR], true)
            || $mime === 'application/pdf'
            || str_starts_with((string) $mime, 'image/')
            || in_array($mime, [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/plain', 'text/csv',
            ], true);
    }

    /**
     * @return array{text: string, alternatives: array<int, string>}|null  null when nothing could be read
     */
    public function read(string $path, ?string $mime = null, ?string $name = null): ?array
    {
        $kind = $this->kind($mime, $name ?? $path);

        $text = match ($kind) {
            'word' => $this->word($path),
            'sheet' => $this->sheet($path),
            'plain' => $this->plain($path),
            'ocr' => null,
            default => null,
        };

        if ($kind === 'ocr') {
            $result = $this->ocr->extractText($path);
            if (! ($result['success'] ?? false)) {
                return null;
            }

            return ['text' => (string) ($result['text'] ?? ''), 'alternatives' => $result['alternatives'] ?? []];
        }

        return $text !== null && trim($text) !== '' ? ['text' => $text, 'alternatives' => []] : null;
    }

    private function kind(?string $mime, string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            in_array($ext, self::WORD, true) || $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'word',
            in_array($ext, self::SHEET, true) || $mime === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'sheet',
            in_array($ext, self::PLAIN, true) || in_array($mime, ['text/plain', 'text/csv'], true) => 'plain',
            in_array($ext, self::OCR, true) || $mime === 'application/pdf' || str_starts_with((string) $mime, 'image/') => 'ocr',
            default => null,
        };
    }

    // ── Word ─────────────────────────────────────────────────────────────

    /** Each paragraph (and table row) of the body on its own line. */
    private function word(string $path): ?string
    {
        $xml = $this->zipEntry($path, 'word/document.xml');
        if ($xml === null) {
            return null;
        }
        $doc = $this->dom($xml);
        if (! $doc) {
            return null;
        }

        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $lines = [];

        // Table rows read across, a cell per " | "; other paragraphs alone.
        foreach ($xpath->query('//w:body/*') as $block) {
            if ($block->localName === 'tbl') {
                foreach ($xpath->query('.//w:tr', $block) as $row) {
                    $cells = [];
                    foreach ($xpath->query('./w:tc', $row) as $cell) {
                        $cells[] = trim(implode(' ', array_map(fn ($p) => $this->paragraph($xpath, $p), iterator_to_array($xpath->query('.//w:p', $cell)))));
                    }
                    $lines[] = implode(' | ', array_filter($cells, fn ($c) => $c !== ''));
                }
            } elseif ($block->localName === 'p') {
                $lines[] = $this->paragraph($xpath, $block);
            }
        }

        return implode("\n", array_filter(array_map('trim', $lines), fn ($l) => $l !== ''));
    }

    private function paragraph(\DOMXPath $xpath, \DOMNode $p): string
    {
        $text = '';
        foreach ($xpath->query('.//w:t|.//w:tab|.//w:br', $p) as $node) {
            $text .= match ($node->localName) {
                'tab' => "\t",
                'br' => ' ',
                default => $node->textContent,
            };
        }

        return $text;
    }

    // ── Excel ────────────────────────────────────────────────────────────

    /** Every sheet, a row per line; dates and times written out. */
    private function sheet(string $path): ?string
    {
        $zip = $this->open($path);
        if (! $zip) {
            return null;
        }

        try {
            $shared = $this->sharedStrings($zip);
            [$dateStyles, $timeStyles] = $this->dateStyles($zip);
            $lines = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if (! preg_match('#^xl/worksheets/sheet\d+\.xml$#', $entry)) {
                    continue;
                }
                $doc = $this->dom((string) $zip->getFromIndex($i));
                if (! $doc) {
                    continue;
                }
                foreach ($doc->getElementsByTagName('row') as $row) {
                    $cells = [];
                    foreach ($row->getElementsByTagName('c') as $cell) {
                        $value = $this->cell($cell, $shared, $dateStyles, $timeStyles);
                        if ($value !== '') {
                            $cells[] = $value;
                        }
                    }
                    if ($cells) {
                        $lines[] = implode(' | ', $cells);
                    }
                }
            }

            return implode("\n", $lines);
        } finally {
            $zip->close();
        }
    }

    private function cell(\DOMElement $cell, array $shared, array $dateStyles, array $timeStyles): string
    {
        $type = $cell->getAttribute('t');
        $style = (int) $cell->getAttribute('s');

        if ($type === 'inlineStr') {
            return trim($cell->textContent);
        }
        $v = $cell->getElementsByTagName('v')->item(0)?->textContent;
        if ($v === null || $v === '') {
            return '';
        }
        if ($type === 's') {
            return trim($shared[(int) $v] ?? '');
        }
        if ($type === 'str' || $type === 'b' || $type === 'e' || ! is_numeric($v)) {
            return trim($v);
        }

        $isDate = in_array($style, $dateStyles, true);
        $isTime = in_array($style, $timeStyles, true);
        if ($isDate || $isTime) {
            return $this->serial((float) $v, $isDate, $isTime);
        }

        return $v;
    }

    /** Excel's day number (from 1899-12-30) as "2026-07-31", "18:00", or both. */
    private function serial(float $serial, bool $date, bool $time): string
    {
        $moment = CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC')->addSeconds((int) round($serial * 86400));
        $parts = [];
        if ($date && $serial >= 1) {
            $parts[] = $moment->format('Y-m-d');
        }
        if ($time && fmod($serial, 1) > 0) {
            $parts[] = $moment->format('H:i');
        }

        return implode(' ', $parts) ?: $moment->format('Y-m-d');
    }

    /** @return array<int, string> */
    private function sharedStrings(\ZipArchive $zip): array
    {
        $doc = $this->dom((string) $zip->getFromName('xl/sharedStrings.xml'));
        if (! $doc) {
            return [];
        }

        $strings = [];
        foreach ($doc->getElementsByTagName('si') as $si) {
            $text = '';
            foreach ($si->getElementsByTagName('t') as $t) {
                $text .= $t->textContent;
            }
            $strings[] = $text;
        }

        return $strings;
    }

    /**
     * Which cell styles show a date, and which a time.
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private function dateStyles(\ZipArchive $zip): array
    {
        $doc = $this->dom((string) $zip->getFromName('xl/styles.xml'));
        if (! $doc) {
            return [[], []];
        }

        // Custom formats: a date has d/m/y in it, a time h or s (outside quotes and [colours]).
        $custom = [];
        foreach ($doc->getElementsByTagName('numFmt') as $fmt) {
            $code = strtolower(preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', $fmt->getAttribute('formatCode')));
            $custom[(int) $fmt->getAttribute('numFmtId')] = [
                'date' => (bool) preg_match('/[dy]|m(?![^;]*[hs])/', $code) && ! preg_match('/^[#0.,%\s]+$/', $code),
                'time' => (bool) preg_match('/h|s/', $code),
            ];
        }

        $dates = [];
        $times = [];
        $xfs = $doc->getElementsByTagName('cellXfs')->item(0);
        if ($xfs) {
            $index = 0;
            foreach ($xfs->getElementsByTagName('xf') as $xf) {
                $id = (int) $xf->getAttribute('numFmtId');
                if (in_array($id, self::DATE_FORMATS, true) || ($custom[$id]['date'] ?? false)) {
                    $dates[] = $index;
                }
                if (in_array($id, self::TIME_FORMATS, true) || ($custom[$id]['time'] ?? false)) {
                    $times[] = $index;
                }
                $index++;
            }
        }

        return [$dates, $times];
    }

    // ── Plain text ───────────────────────────────────────────────────────

    private function plain(string $path): ?string
    {
        $text = @file_get_contents($path, false, null, 0, 2_000_000);
        if ($text === false) {
            return null;
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        // A CSV reads like a spreadsheet: its cells joined by " | ".
        if (str_ends_with(strtolower($path), '.csv') || substr_count(strtok($text, "\n") ?: '', ',') >= 2) {
            $lines = [];
            foreach (preg_split('/\R/', $text) as $line) {
                $cells = array_filter(array_map('trim', str_getcsv($line)), fn ($c) => $c !== '');
                if ($cells) {
                    $lines[] = implode(' | ', $cells);
                }
            }

            return implode("\n", $lines);
        }

        return $text;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function open(string $path): ?\ZipArchive
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }
        $zip = new \ZipArchive();

        return $zip->open($path) === true ? $zip : null;
    }

    private function zipEntry(string $path, string $entry): ?string
    {
        $zip = $this->open($path);
        if (! $zip) {
            return null;
        }
        $content = $zip->getFromName($entry);
        $zip->close();

        return $content === false ? null : $content;
    }

    private function dom(string $xml): ?\DOMDocument
    {
        if (trim($xml) === '') {
            return null;
        }
        $doc = new \DOMDocument();
        // No network, no entity expansion: an uploaded file is untrusted.
        $ok = @$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);

        return $ok ? $doc : null;
    }
}
