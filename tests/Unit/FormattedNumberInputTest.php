<?php

namespace Tests\Unit;

use App\Filament\Support\FormattedNumberInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FormattedNumberInputTest extends TestCase
{
    public static function integerCases(): array
    {
        return [
            'empty string'        => ['', null],
            'whitespace'          => ['   ', null],
            'null'                => [null, null],
            'plain'               => ['1234', 1234],
            'grouped'             => ['1,234', 1234],
            'grouped millions'    => ['1,234,567', 1234567],
            'padded'              => [' 42 ', 42],
            'zero'                => ['0', 0],
            'leading zeros'       => ['007', 7],
            'int passthrough'     => [15, 15],
            'decimal in int mode' => ['1,234.50', null],
            'zero fraction ok'    => ['12.00', 12],
            'scientific'          => ['1e5', null],
            'bad grouping'        => ['1,2,3', null],
            'short group'         => ['12,5', null],
            'trailing comma'      => ['1,234,', null],
            'negative string'     => ['-5', null],
            'negative int'        => [-5, null],
            'plus sign'           => ['+5', null],
            'hex'                 => ['0x1A', null],
            'letters'             => ['12abc', null],
            'inner space'         => ['1 234', null],
            'bool'                => [true, null],
            'array'               => [['1'], null],
            'huge (would wrap)'   => ['9999999999999999999999', null],
        ];
    }

    #[DataProvider('integerCases')]
    public function test_parse_integer(mixed $input, ?int $expected): void
    {
        $this->assertSame($expected, FormattedNumberInput::parse($input, false));
    }

    public static function decimalCases(): array
    {
        return [
            'empty'             => ['', null],
            'null'              => [null, null],
            'grouped'           => ['1,234', 1234.0],
            'grouped decimal'   => ['1,234.50', 1234.5],
            'one decimal'       => ['0.5', 0.5],
            'trailing dot'      => ['12.', 12.0],
            'three decimals'    => ['1.234', null],
            'scientific'        => ['1e5', null],
            'bad grouping'      => ['1,2,3', null],
            'comma decimal'     => ['12,5', null],
            'negative'          => ['-1.50', null],
            'negative float'    => [-1.5, null],
            'float passthrough' => [1250.5, 1250.5],
            'two dots'          => ['1.2.3', null],
            'no integer part'   => ['.5', null],
        ];
    }

    #[DataProvider('decimalCases')]
    public function test_parse_decimal(mixed $input, ?float $expected): void
    {
        $this->assertSame($expected, FormattedNumberInput::parse($input, true));
    }

    public function test_parse_does_not_clamp_so_the_bound_rule_can_reject_over_range_values(): void
    {
        // parse() only refuses values that would overflow the platform int;
        // the column bound (2,147,483,647) is enforced by the validation rule
        // and again by StockMovementService — see FormattedNumberInputRuleTest.
        $this->assertSame(2147483648, FormattedNumberInput::parse('2,147,483,648', false));
        $this->assertGreaterThan(FormattedNumberInput::MAX_INTEGER, FormattedNumberInput::parse('2147483648', false));
    }
}
