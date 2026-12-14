<?php

namespace App\Filament\Support;

use Closure;
use Filament\Forms\Components\TextInput;

/**
 * Text input that shows thousands separators while typing.
 *
 * Accepted input (server side, which is what counts):
 *   - digits, optionally grouped in threes with commas: 1234 / 1,234 / 1,234,567
 *   - when decimals are allowed, a dot and at most two decimals: 1,234.5
 * Rejected: signs, scientific notation (1e5), malformed grouping (1,2,3 or
 * 12,5), more than two decimals, and values outside the column's range.
 */
class FormattedNumberInput
{
    /** Signed INT columns: products.quantity, batches.quantity. */
    public const MAX_INTEGER = 2147483647;

    /** DECIMAL(10,2): products.price, batches.landed_cost. */
    public const MAX_DECIMAL_10_2 = 99999999.99;

    /** DECIMAL(12,2): stock_movements.unit_price / total_price. */
    public const MAX_DECIMAL_12_2 = 9999999999.99;

    public static function make(
        string $name,
        bool $allowDecimals = false,
        float|int|null $min = 0,
        float|int|null $max = null,
    ): TextInput {
        return static::configure(TextInput::make($name), $allowDecimals, $min, $max);
    }

    public static function configure(
        TextInput $input,
        bool $allowDecimals = false,
        float|int|null $min = 0,
        float|int|null $max = null,
    ): TextInput {
        $max ??= $allowDecimals ? self::MAX_DECIMAL_10_2 : self::MAX_INTEGER;

        $pattern = $allowDecimals ? '[^0-9.]' : '[^0-9]';
        $charRegex = $allowDecimals ? '[0-9.]' : '[0-9]';

        $onInputJs = implode(' ', [
            'let el = $el;',
            'let v = el.value;',
            'let sel = el.selectionStart ?? v.length;',
            // Where decimals are allowed, a comma is a decimal point when it
            // cannot be a thousands separator: typed by hand (grouping commas
            // are inserted automatically), or pasted as "12,5" / "12,50".
            // Previously it was dropped, silently turning 12,5 into 125.
            $allowDecimals
                ? "if (! v.includes('.')) {"
                    . " if (\$event.data === ',' && sel > 0 && v[sel - 1] === ',') { v = v.slice(0, sel - 1) + '.' + v.slice(sel); }"
                    . " else if ((\$event.inputType === 'insertFromPaste' || \$event.inputType === 'insertFromDrop') && /^\\s*\\d+,\\d{1,2}\\s*$/.test(v)) { v = v.replace(',', '.'); }"
                    . ' }'
                : '',
            "let before = v.slice(0, sel).replace(/{$pattern}/g, '').length;",
            "let raw = v.replace(/{$pattern}/g, '');",
            $allowDecimals
                ? "let parts = raw.split('.'); if (parts.length > 2) { raw = parts[0] + '.' + parts.slice(1).join(''); parts = raw.split('.'); }"
                : 'let parts = [raw];',
            "let intPart = (parts[0] || '').replace(/^0+(?=\\d)/, '');",
            "let formatted = intPart.replace(/\\B(?=(\\d{3})+(?!\\d))/g, ',');",
            $allowDecimals
                ? "if (parts.length > 1) { formatted = (formatted || '0') + '.' + parts[1].slice(0, 2); }"
                : '',
            'if (el.value !== formatted) {',
            '  el.value = formatted;',
            '  let pos = 0, seen = 0;',
            '  while (pos < formatted.length && seen < before) {',
            "    if (/{$charRegex}/.test(formatted[pos])) seen++;",
            '    pos++;',
            '  }',
            '  el.setSelectionRange(pos, pos);',
            '}',
        ]);

        return $input
            ->type('text')
            ->inputMode($allowDecimals ? 'decimal' : 'numeric')
            ->extraInputAttributes([
                'x-on:input' => $onInputJs,
                'autocomplete' => 'off',
                'maxlength' => 20,
            ])
            ->formatStateUsing(function ($state) use ($allowDecimals): ?string {
                if ($state === null || $state === '') {
                    return null;
                }

                $clean = static::normalize($state, true);
                if ($clean === null) {
                    return (string) $state;
                }

                $num = (float) $clean;
                if (! $allowDecimals || floor($num) == $num) {
                    return number_format($num, 0, '.', ',');
                }

                return rtrim(rtrim(number_format($num, 2, '.', ','), '0'), '.');
            })
            ->dehydrateStateUsing(fn ($state): int|float|null => static::parse($state, $allowDecimals))
            ->rule(function () use ($allowDecimals, $min, $max): Closure {
                return function (string $attribute, $value, Closure $fail) use ($allowDecimals, $min, $max): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    $clean = static::normalize($value, true);

                    if ($clean === null) {
                        $fail($allowDecimals
                            ? 'The :attribute field must be a plain number such as 1,250 or 1250.50 (use a dot for decimals, at most 2 decimal places).'
                            : 'The :attribute field must be a whole number such as 1,250 or 1250.');

                        return;
                    }

                    if (! $allowDecimals && str_contains($clean, '.')) {
                        $fail('The :attribute field must be a whole number.');

                        return;
                    }

                    $num = (float) $clean;

                    if ($min !== null && $num < $min) {
                        $fail('The :attribute field must be at least ' . static::display($min) . '.');

                        return;
                    }

                    if ($max !== null && $num > $max) {
                        $fail('The :attribute field must not be greater than ' . static::display($max) . '.');
                    }
                };
            });
    }

    /**
     * Strictly parse user input. Returns null for empty or malformed input
     * (and, for integers, for anything with a decimal part).
     */
    public static function parse(mixed $value, bool $allowDecimals = false): int|float|null
    {
        $clean = static::normalize($value, $allowDecimals);

        if ($clean === null) {
            return null;
        }

        if ($allowDecimals) {
            return round((float) $clean, 2);
        }

        // Guard the int cast: anything beyond the platform int would wrap.
        return strlen($clean) > 15 ? null : (int) $clean;
    }

    /**
     * Canonical numeric string ("1234" / "1234.5") or null when the input is
     * empty or not in an accepted format.
     */
    public static function normalize(mixed $value, bool $allowDecimals = false): ?string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value >= 0 ? (string) $value : null;
        }

        if (is_float($value)) {
            if (! is_finite($value) || $value < 0 || $value >= 1e15) {
                return null;
            }

            // Values coming from PHP (model attributes, defaults), not from typing.
            $value = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        // Integer part: plain digits, or groups of three separated by commas.
        // Fraction: a dot and one or two digits.
        if (! preg_match('/^(\d+|\d{1,3}(?:,\d{3})+)(?:\.(\d{0,2}))?$/', $value, $m)) {
            return null;
        }

        $int = ltrim(str_replace(',', '', $m[1]), '0');
        $int = $int === '' ? '0' : $int;
        $fraction = rtrim($m[2] ?? '', '0');

        if ($fraction !== '' && ! $allowDecimals) {
            return null;
        }

        return $fraction === '' ? $int : "{$int}.{$fraction}";
    }

    protected static function display(float|int $number): string
    {
        return floor($number) == $number
            ? number_format($number, 0, '.', ',')
            : number_format($number, 2, '.', ',');
    }
}
