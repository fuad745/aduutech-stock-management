<?php

namespace App\Filament\Support;

use Closure;
use Filament\Forms\Components\TextInput;

class FormattedNumberInput
{
    public static function make(string $name, bool $allowDecimals = false, float|int|null $min = 0): TextInput
    {
        return static::configure(TextInput::make($name), $allowDecimals, $min);
    }

    public static function configure(TextInput $input, bool $allowDecimals = false, float|int|null $min = 0): TextInput
    {
        $pattern = $allowDecimals ? '[^0-9.]' : '[^0-9]';
        $charRegex = $allowDecimals ? '[0-9.]' : '[0-9]';

        $onInputJs = implode(' ', [
            'let el = $el;',
            'let sel = el.selectionStart ?? el.value.length;',
            "let before = el.value.slice(0, sel).replace(/{$pattern}/g, '').length;",
            "let raw = el.value.replace(/{$pattern}/g, '');",
            $allowDecimals
                ? "let parts = raw.split('.'); if (parts.length > 2) { raw = parts[0] + '.' + parts.slice(1).join(''); parts = raw.split('.'); }"
                : 'let parts = [raw];',
            "let intPart = (parts[0] || '').replace(/^0+(?=\\d)/, '');",
            "let formatted = intPart.replace(/\\B(?=(\\d{3})+(?!\\d))/g, ',');",
            $allowDecimals
                ? "if (parts.length > 1) { formatted += '.' + parts[1].slice(0, 2); }"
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
            ])
            ->formatStateUsing(function ($state) use ($allowDecimals): ?string {
                if ($state === null || $state === '') {
                    return null;
                }

                $clean = str_replace(',', '', (string) $state);
                if (! is_numeric($clean)) {
                    return (string) $state;
                }

                $num = (float) $clean;
                if (! $allowDecimals || floor($num) == $num) {
                    return number_format($num, 0, '.', ',');
                }

                return rtrim(rtrim(number_format($num, 2, '.', ','), '0'), '.');
            })
            ->dehydrateStateUsing(function ($state) use ($allowDecimals): int|float|null {
                if ($state === null || $state === '') {
                    return null;
                }

                $clean = str_replace(',', '', trim((string) $state));
                if (! is_numeric($clean)) {
                    return null;
                }

                return $allowDecimals ? round((float) $clean, 2) : (int) $clean;
            })
            ->rule(function () use ($allowDecimals, $min): Closure {
                return function (string $attribute, $value, Closure $fail) use ($allowDecimals, $min): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    $clean = str_replace(',', '', trim((string) $value));
                    if (! is_numeric($clean)) {
                        $fail('The :attribute field must be a valid number.');
                        return;
                    }

                    if (! $allowDecimals && str_contains($clean, '.')) {
                        $fail('The :attribute field must be a whole number.');
                        return;
                    }

                    $num = (float) $clean;
                    if ($min !== null && $num < $min) {
                        $fail("The :attribute field must be at least {$min}.");
                    }
                };
            });
    }

    public static function parse(mixed $value, bool $allowDecimals = false): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $clean = str_replace(',', '', trim((string) $value));
        if (! is_numeric($clean)) {
            return null;
        }

        return $allowDecimals ? round((float) $clean, 2) : (int) $clean;
    }
}
