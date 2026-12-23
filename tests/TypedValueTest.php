<?php

declare(strict_types=1);

namespace Alif\Export\Tests;

use Alif\Export\Helpers\Writers\TypedValue;
use Alif\QueryFilter\Enums\FieldType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TypedValueTest extends TestCase
{
    /** @return array<string, array{string, string}> Value as the database gives it, and as csv writes it. */
    public static function paddedDecimals(): array
    {
        return [
            'whole rate' => ['12050.000000000000000', '12050'],
            'small rate' => ['0.000082987551867', '0.000082987551867'],
            'zero' => ['0.000000000000000', '0'],
            'amount' => ['5.250000', '5.25'],
            'negative' => ['-100.0000', '-100'],
            'whole number' => ['1200', '1200'],
            'exponent' => ['1.5e10', '1.5e10'],
        ];
    }

    #[DataProvider('paddedDecimals')]
    public function test_the_zeros_ending_a_fraction_do_not_make_a_number_text(string $value, string $csv): void
    {
        $cell = TypedValue::of(FieldType::Decimal, $value);

        $this->assertSame(FieldType::Decimal, $cell->type);
        $this->assertEquals((float) $value, $cell->value);
        $this->assertSame($csv, $cell->raw);
    }

    public function test_a_number_with_more_significant_digits_than_excel_keeps_stays_text(): void
    {
        $cell = TypedValue::of(FieldType::Decimal, '12050.123456789012345');

        $this->assertSame(FieldType::String, $cell->type);
        $this->assertSame('12050.123456789012345', $cell->value);
    }

    public function test_a_text_column_keeps_its_zeros(): void
    {
        $this->assertSame('1.500', TypedValue::of(FieldType::String, '1.500')->value);
    }
}
