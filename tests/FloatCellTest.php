<?php

declare(strict_types=1);

namespace Alif\Export\Tests;

use Alif\Export\Helpers\Writers\CsvWriter;
use Alif\Export\Helpers\Writers\Line;
use Alif\Export\Helpers\Writers\XlsxWriter;
use ZipArchive;

/** A float cell keeps the 15 significant digits Excel holds although PHP prints 14 by default (`precision`). */
final class FloatCellTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['export' => require __DIR__.'/../config/export.php']);
    }

    /** @return list<float> */
    private function amounts(): array
    {
        return [1234567890123.45, 0.1 + 0.2, 5.0, -2.5];
    }

    public function test_csv_writes_every_significant_digit_of_a_float(): void
    {
        $precision = ini_get('precision');
        $path = (string) tempnam(sys_get_temp_dir(), 'flt');
        (new CsvWriter)->write(['A', 'B', 'C', 'D'], [], [new Line(0, $this->amounts())], $path);
        $lines = preg_split('/\R/', trim(ltrim((string) file_get_contents($path), "\xEF\xBB\xBF")));
        unlink($path);

        $this->assertSame('1234567890123.45,0.3,5,-2.5', $lines[1]);
        $this->assertSame($precision, ini_get('precision'));
    }

    public function test_xlsx_writes_every_significant_digit_of_a_float(): void
    {
        $precision = ini_get('precision');
        $path = (string) tempnam(sys_get_temp_dir(), 'flt');
        (new XlsxWriter)->write(['A', 'B', 'C', 'D'], [], [new Line(0, $this->amounts())], $path);
        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        preg_match_all('/<v>([^<]*)<\/v>/', $sheet, $values);
        $this->assertSame(['1234567890123.45', '0.3', '5', '-2.5'], $values[1]);
        $this->assertSame($precision, ini_get('precision'));
    }
}
