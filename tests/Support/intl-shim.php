<?php

/**
 * Minimal stand-in for ext-intl's NumberFormatter, loaded by tests/bootstrap.php
 * ONLY when the intl extension is missing. English formatting only; it exists
 * so pages that call Illuminate\Support\Number can render in tests. It is never
 * loaded by the application itself.
 */

namespace Illuminate\Support {
    if (! function_exists(__NAMESPACE__ . '\extension_loaded')) {
        /** Shadows the global function for Illuminate\Support\Number's intl check. */
        function extension_loaded(string $extension): bool
        {
            return $extension === 'intl' || \extension_loaded($extension);
        }
    }
}

namespace {
    if (! class_exists('NumberFormatter', false)) {
        class NumberFormatter
        {
            public const DECIMAL = 1;
            public const CURRENCY = 2;
            public const PERCENT = 3;
            public const SPELLOUT = 5;
            public const ORDINAL = 6;
            public const TYPE_INT32 = 1;
            public const TYPE_DOUBLE = 3;
            public const MAX_FRACTION_DIGITS = 6;
            public const MIN_FRACTION_DIGITS = 7;
            public const FRACTION_DIGITS = 8;
            public const DEFAULT_RULESET = 6;

            private ?int $min = null;
            private ?int $max = null;

            public function __construct(private string $locale, private int $style, ?string $pattern = null)
            {
            }

            public function setAttribute(int $attribute, int|float $value): bool
            {
                if ($attribute === self::FRACTION_DIGITS) {
                    $this->min = $this->max = (int) $value;
                } elseif ($attribute === self::MAX_FRACTION_DIGITS) {
                    $this->max = (int) $value;
                } elseif ($attribute === self::MIN_FRACTION_DIGITS) {
                    $this->min = (int) $value;
                }

                return true;
            }

            public function setTextAttribute(int $attribute, string $value): bool
            {
                return true;
            }

            public function format(int|float $number, int $type = 0): string|false
            {
                if ($this->style === self::PERCENT) {
                    return $this->decimal($number * 100, 0, $this->max ?? 0) . '%';
                }

                return $this->decimal($number, $this->min ?? 0, $this->max ?? 3);
            }

            public function formatCurrency(float $amount, string $currency): string|false
            {
                return $currency . ' ' . $this->decimal($amount, $this->min ?? 2, $this->max ?? 2);
            }

            public function parse(string $string, int $type = self::TYPE_DOUBLE, &$offset = null): int|float|false
            {
                $clean = str_replace(',', '', trim($string));

                if (! is_numeric($clean)) {
                    return false;
                }

                return $type === self::TYPE_INT32 ? (int) $clean : (float) $clean;
            }

            private function decimal(int|float $number, int $min, int $max): string
            {
                $max = max($min, $max);
                $formatted = number_format((float) $number, $max, '.', ',');

                if ($max > $min && str_contains($formatted, '.')) {
                    [$int, $fraction] = explode('.', $formatted);
                    $fraction = rtrim($fraction, '0');
                    $fraction = str_pad($fraction, $min, '0');
                    $formatted = $fraction === '' ? $int : "{$int}.{$fraction}";
                }

                return $formatted;
            }
        }
    }
}
