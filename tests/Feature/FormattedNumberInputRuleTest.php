<?php

namespace Tests\Feature;

use App\Filament\Support\FormattedNumberInput;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Runs the validation closure the input attaches to the field, i.e. what the
 * server actually enforces on submit.
 */
class FormattedNumberInputRuleTest extends TestCase
{
    private function passes(mixed $value, bool $decimals = false, float|int|null $min = 0, float|int|null $max = null): bool
    {
        $input = FormattedNumberInput::make('qty', $decimals, $min, $max);

        $rules = collect($input->getValidationRules())
            ->filter(fn ($rule) => $rule instanceof \Closure)
            ->values()
            ->all();

        $this->assertNotEmpty($rules, 'the input registers no closure rule');

        return Validator::make(['qty' => $value], ['qty' => $rules])->passes();
    }

    public static function cases(): array
    {
        return [
            // value, decimals, min, max, passes
            'grouped int'            => ['1,234', false, 0, null, true],
            'int at column max'      => ['2,147,483,647', false, 0, null, true],
            'int over column max'    => ['2,147,483,648', false, 0, null, false],
            'decimal in int field'   => ['1.5', false, 0, null, false],
            'scientific'             => ['1e5', false, 0, null, false],
            'bad grouping'           => ['1,2,3', false, 0, null, false],
            'negative'               => ['-1', false, 0, null, false],
            'below min'              => ['0', false, 1, null, false],
            'decimal ok'             => ['1,234.50', true, 0, null, true],
            'decimal at 10,2 max'    => ['99,999,999.99', true, 0, null, true],
            'decimal over 10,2 max'  => ['100,000,000', true, 0, null, false],
            'decimal custom max'     => ['9,999,999,999.99', true, 0, FormattedNumberInput::MAX_DECIMAL_12_2, true],
            'decimal over 12,2 max'  => ['10,000,000,000', true, 0, FormattedNumberInput::MAX_DECIMAL_12_2, false],
            'three decimals'         => ['1.234', true, 0, null, false],
        ];
    }

    #[DataProvider('cases')]
    public function test_rule(mixed $value, bool $decimals, float|int|null $min, float|int|null $max, bool $expected): void
    {
        $this->assertSame($expected, $this->passes($value, $decimals, $min, $max));
    }

    public function test_input_is_a_text_input_so_commas_survive_the_browser(): void
    {
        $this->assertInstanceOf(TextInput::class, FormattedNumberInput::make('qty'));
        $this->assertSame('text', FormattedNumberInput::make('qty')->getType());
    }
}
