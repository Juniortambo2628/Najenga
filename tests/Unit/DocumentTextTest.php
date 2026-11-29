<?php

namespace Tests\Unit;

use App\Services\Documents\DocumentText;
use App\Services\OcrService;
use App\Services\Tasks\TaskDetector;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class DocumentTextTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
        parent::tearDown();
    }

    /** A real .docx: a paragraph, then a table. */
    public static function makeDocx(string $path, array $paragraphs, array $rows = []): void
    {
        $p = fn ($t) => '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($t) . '</w:t></w:r></w:p>';
        $body = implode('', array_map($p, $paragraphs));
        if ($rows) {
            $body .= '<w:tbl>' . implode('', array_map(fn ($r) => '<w:tr>' . implode('', array_map(fn ($c) => '<w:tc>' . $p($c) . '</w:tc>', $r)) . '</w:tr>', $rows)) . '</w:tbl>';
        }
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>');
        $zip->close();
    }

    /**
     * A real .xlsx. Each cell: a string, a number, or ['date' => serial] / ['datetime' => serial].
     */
    public static function makeXlsx(string $path, array $rows): void
    {
        $strings = [];
        $sheetRows = '';
        foreach ($rows as $r => $row) {
            $cells = '';
            foreach (array_values($row) as $c => $value) {
                $ref = chr(65 + $c) . ($r + 1);
                if (is_array($value)) {
                    $style = isset($value['date']) ? 1 : 2;
                    $cells .= "<c r=\"{$ref}\" s=\"{$style}\"><v>" . ($value['date'] ?? $value['datetime']) . '</v></c>';
                } elseif (is_numeric($value)) {
                    $cells .= "<c r=\"{$ref}\"><v>{$value}</v></c>";
                } else {
                    $strings[] = $value;
                    $cells .= "<c r=\"{$ref}\" t=\"s\"><v>" . (count($strings) - 1) . '</v></c>';
                }
            }
            $sheetRows .= '<row r="' . ($r + 1) . '">' . $cells . '</row>';
        }
        $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', "<?xml version=\"1.0\"?><sst {$ns}>" . implode('', array_map(fn ($s) => '<si><t>' . htmlspecialchars($s) . '</t></si>', $strings)) . '</sst>');
        // Style 0: general; 1: a built-in date (14); 2: a custom date and time.
        $zip->addFromString('xl/styles.xml', "<?xml version=\"1.0\"?><styleSheet {$ns}><numFmts count=\"1\"><numFmt numFmtId=\"164\" formatCode=\"dd/mm/yyyy hh:mm\"/></numFmts><cellXfs count=\"3\"><xf numFmtId=\"0\"/><xf numFmtId=\"14\"/><xf numFmtId=\"164\"/></cellXfs></styleSheet>");
        $zip->addFromString('xl/worksheets/sheet1.xml', "<?xml version=\"1.0\"?><worksheet {$ns}><sheetData>{$sheetRows}</sheetData></worksheet>");
        $zip->close();
    }

    private function temp(string $ext): string
    {
        return $this->files[] = tempnam(sys_get_temp_dir(), 'doc') . '.' . $ext;
    }

    private function reader(): DocumentText
    {
        return new DocumentText($this->createMock(OcrService::class));
    }

    public function test_a_word_document_paragraphs_and_tables(): void
    {
        $path = $this->temp('docx');
        self::makeDocx($path, ['Minutes of the site meeting', 'Next site meeting on 14 July 2099 at 10:30 am.'], [['Action', 'Due date'], ['Submit the structural drawings', '20/07/2099']]);

        $text = $this->reader()->read($path, null, 'minutes.docx')['text'];

        $this->assertSame("Minutes of the site meeting\nNext site meeting on 14 July 2099 at 10:30 am.\nAction | Due date\nSubmit the structural drawings | 20/07/2099", $text);
    }

    public function test_a_spreadsheet_with_excel_dates_and_times(): void
    {
        $path = $this->temp('xlsx');
        // 46234 = 2026-07-31; .75 = 18:00
        self::makeXlsx($path, [['Task', 'Due date', 'Cost'], ['Order roofing sheets', ['date' => 46234], 125000], ['Crane on site', ['datetime' => 46234.75], 0]]);

        $text = $this->reader()->read($path, null, 'programme.xlsx')['text'];

        $this->assertSame("Task | Due date | Cost\nOrder roofing sheets | 2026-07-31 | 125000\nCrane on site | 2026-07-31 18:00 | 0", $text);
    }

    public function test_a_csv(): void
    {
        $path = $this->temp('csv');
        file_put_contents($path, "Task,Deadline,Owner\n\"Pay the mason, week 3\",2099-08-01,Grace\n");

        $this->assertSame("Task | Deadline | Owner\nPay the mason, week 3 | 2099-08-01 | Grace", $this->reader()->read($path, 'text/csv', 'plan.csv')['text']);
    }

    public function test_which_files_can_be_read(): void
    {
        $this->assertTrue(DocumentText::readable(null, 'Programme.XLSX'));
        $this->assertTrue(DocumentText::readable('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'x'));
        $this->assertTrue(DocumentText::readable('image/png', 'a.png'));
        $this->assertFalse(DocumentText::readable('application/msword', 'old.doc'));
        $this->assertFalse(DocumentText::readable('application/zip', 'site.zip'));
    }

    public function test_a_broken_file_reads_as_nothing(): void
    {
        $path = $this->temp('docx');
        file_put_contents($path, 'not a zip');

        $this->assertNull($this->reader()->read($path, null, 'broken.docx'));
    }

    public function test_the_rows_of_a_programme_become_to_dos(): void
    {
        $text = "Programme of works\nTask | Due date | Cost\nOrder roofing sheets | 2099-07-31 | 125000\nSite meeting with the engineer | 2099-07-14 10:30\nCrane on site | 2099-08-02 18:00\nTotal | | 125000";

        $found = (new TaskDetector())->detect($text, ['kind' => 'unknown'], CarbonImmutable::parse('2099-07-01'));

        $titles = array_column($found, 'title', 'due_on');
        $this->assertSame('Order roofing sheets', $titles['2099-07-31']);
        $this->assertSame('Crane on site', $titles['2099-08-02']);
        $this->assertSame('18:00', collect($found)->firstWhere('due_on', '2099-08-02')['due_time']);
        // The meeting row is a meeting, not a deadline.
        $this->assertSame('meeting', collect($found)->firstWhere('due_on', '2099-07-14')['kind']);
        $this->assertCount(3, $found);
    }

    public function test_a_table_with_no_date_column_suggests_nothing(): void
    {
        $text = "Item | Quantity | Price\nCement 50kg | 40 | 32000";

        $this->assertSame([], (new TaskDetector())->detect($text, ['kind' => 'unknown'], CarbonImmutable::parse('2099-07-01')));
    }
}
