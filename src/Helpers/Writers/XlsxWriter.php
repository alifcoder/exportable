<?php

declare(strict_types=1);

namespace Alif\Export\Helpers\Writers;

use Alif\Export\Exceptions\ExportException;
use Alif\Export\Helpers\ExportStyle;
use Alif\QueryFilter\Enums\FieldType;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer as SpoutWriter;

/**
 * Streams rows to a local file, so memory stays flat. Text is always a StringCell: a leading "=" is never a
 * formula. Dates are real Excel dates. Fonts, header look, number and date formats and column widths come from
 * `export.style`.
 */
final class XlsxWriter implements Writer
{
    /** The most characters Excel keeps in one cell. */
    private const int MAX_CELL_CHARACTERS = 32767;

    public function __construct(private readonly ExportStyle $style = new ExportStyle) {}

    /** Writes the headings and all lines to the xlsx file, then lets `XlsxPackage` finish it. */
    public function write(array $headings, array $types, iterable $lines, string $path, array $widths = []): int
    {
        $options = new Options;
        // Longest text per column, sub rows included: it sizes the columns once every row is known.
        $longest = $widths !== [] ? $widths : array_map(mb_strlen(...), $headings);

        $writer = new SpoutWriter($options);
        try {
            $writer->openToFile($path);
        } catch (IOException $e) {
            throw ExportException::storageWriteFailed($e->getMessage());
        }

        // A number cell is written as PHP prints the float: the shortest form that reads back the same, not `precision` digits.
        $precision = ini_set('precision', '-1');
        try {
            $header = $this->headerStyle();
            $writer->addRow(new Row(array_map(fn (string $heading): StringCell => new StringCell($heading, $header), $headings)));

            $styles = $this->cellStyles();

            // One byte per written row, the heading row first: how deep it sits, for the outline below.
            $depths = "\0";
            $count = 0;
            foreach ($lines as $line) {
                $cells = $line->heading
                    ? $this->headings($line, $header, $longest)
                    : $this->cells($line, $styles, $longest);
                $writer->addRow(new Row([...array_fill(0, $line->depth, new StringCell('', null)), ...$cells]));
                $depths .= chr(min(255, $line->depth));
                $count++;
            }
        } finally {
            ini_set('precision', (string) $precision);
            $writer->close();
        }

        (new XlsxPackage)->finish($path, $depths, $this->columnWidths($longest));

        return $count;
    }

    /** The default style of a cell: the configured font, centered. */
    private function baseStyle(): Style
    {
        return $this->centered((new Style)->setFontName($this->style->fontName())->setFontSize($this->style->fontSize()));
    }

    /** Centers the cell, both across and up and down. */
    private function centered(Style $style): Style
    {
        return $style->setCellAlignment(CellAlignment::CENTER)->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
    }

    /**
     * Column widths in characters: the longest text plus padding, clamped to min..max.
     *
     * @param  array<int, int>  $longest
     * @return array<int, float>
     */
    private function columnWidths(array $longest): array
    {
        return array_map(
            fn (int $length): float => min($this->style->maxColumnWidth(), max($this->style->minColumnWidth(), $length + $this->style->columnPadding())),
            $longest,
        );
    }

    /**
     * Makes the cells of a heading line (the labels of a list) and remembers their widths.
     *
     * @param  array<int, int>  $longest
     * @return list<StringCell>
     */
    private function headings(Line $line, Style $style, array &$longest): array
    {
        $cells = [];

        foreach ($line->cells as $i => $heading) {
            $text = (string) $heading;
            $at = $line->depth + $i;
            $longest[$at] = max($longest[$at] ?? 0, mb_strlen($text));
            $cells[] = new StringCell($text, $style);
        }

        return $cells;
    }

    /** The style of the header row: font, size, color, background and bold from the config. */
    private function headerStyle(): Style
    {
        $style = $this->centered((new Style)
            ->setFontName($this->style->fontName())
            ->setFontSize($this->style->headerFontSize())
            ->setFontColor($this->rgb($this->style->headerFontColor()))
            ->setBackgroundColor($this->style->headerBackground()));

        return $this->style->headerBold() ? $style->setFontBold() : $style;
    }

    /** The style config holds ARGB; the spreadsheet library adds the alpha itself, so it takes the RGB part. */
    private function rgb(string $argb): string
    {
        return substr($argb, -6);
    }

    /** @return array<string, Style> A style per cell type, built once per file. */
    private function cellStyles(): array
    {
        $format = fn (string $format): Style => (clone $this->baseStyle())->setFormat($format);

        return [
            FieldType::String->value => $this->baseStyle(),
            FieldType::Integer->value => $format($this->style->integerFormat()),
            FieldType::Decimal->value => $format($this->style->numberFormat()),
            FieldType::Date->value => $format($this->style->dateCellFormat()),
            FieldType::DateTime->value => $format($this->style->dateTimeCellFormat()),
            FieldType::Time->value => $format($this->style->timeCellFormat()),
        ];
    }

    /**
     * @param  array<string, Style>  $styles
     * @param  array<int, int>  $longest
     * @return list<NumericCell|StringCell|DateTimeCell>
     */
    private function cells(Line $line, array $styles, array &$longest): array
    {
        $cells = [];

        foreach ($line->cells as $i => $value) {
            $cell = TypedValue::of($line->types[$i] ?? null, $value);
            $style = $styles[$cell->type->value] ?? $styles[FieldType::String->value];

            $cells[] = match ($cell->type) {
                FieldType::Integer, FieldType::Decimal => new NumericCell($cell->value, $style),
                FieldType::Date, FieldType::DateTime, FieldType::Time => new DateTimeCell($cell->value->toDateTimeImmutable(), $style),
                FieldType::Boolean => new StringCell($this->style->booleanLabel($cell->value), $style),
                default => new StringCell($this->fitInCell((string) $cell->value), $style),
            };

            $at = $line->depth + $i;
            $longest[$at] = max($longest[$at] ?? 0, $this->length($cell));
        }

        return $cells;
    }

    /** A cell holds at most 32,767 characters; a longer text is cut there instead of failing the whole file. */
    private function fitInCell(string $text): string
    {
        // U+FFFE and U+FFFF are not allowed in XML: one of them makes Excel report the whole file as corrupt.
        $text = str_replace(["\u{FFFE}", "\u{FFFF}"], '', $text);

        return mb_strlen($text) > self::MAX_CELL_CHARACTERS ? mb_substr($text, 0, self::MAX_CELL_CHARACTERS) : $text;
    }

    /** How many characters the cell shows: the text, a number with its separators and decimals, a date by its format. */
    private function length(TypedValue $cell): int
    {
        return match ($cell->type) {
            FieldType::Integer => strlen(number_format((float) $cell->value, 0)),
            FieldType::Decimal => strlen(number_format((float) $cell->value, 2)),
            FieldType::Date => strlen($this->style->dateCellFormat()),
            FieldType::DateTime => strlen($this->style->dateTimeCellFormat()),
            FieldType::Time => strlen($this->style->timeCellFormat()),
            FieldType::Boolean => mb_strlen($this->style->booleanLabel($cell->value)),
            default => mb_strlen((string) $cell->value),
        };
    }
}
