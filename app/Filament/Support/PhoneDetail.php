<?php

namespace App\Filament\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * Presentation helper for table columns on phones.
 *
 * Secondary columns are hidden below the `md` breakpoint (visibleFrom('md'));
 * their facts are folded into the description line of the main column inside
 * a `.aduu-phone-only` span (public/css/aduu-panel.css), which is hidden from
 * `md` up - so nothing is shown twice on desktop.
 */
class PhoneDetail
{
    /**
     * @param  array<int, string | Htmlable | null>  $always  shown at every width
     * @param  array<int, string | Htmlable | null>  $phone   shown below `md` only
     */
    public static function make(array $always = [], array $phone = []): ?HtmlString
    {
        $always = static::join($always);
        $phone = static::join($phone);

        if ($always === '' && $phone === '') {
            return null;
        }

        $html = $always;

        if ($phone !== '') {
            $html .= '<span class="aduu-phone-only">' . ($always !== '' ? ' · ' : '') . $phone . '</span>';
        }

        return new HtmlString($html);
    }

    /** A small Filament badge, for use inside a description line. */
    public static function badge(string $label, string $color = 'gray'): HtmlString
    {
        return new HtmlString(Blade::render(
            '<x-filament::badge :color="$color" size="sm" class="aduu-inline-badge">{{ $label }}</x-filament::badge>',
            ['label' => $label, 'color' => $color],
        ));
    }

    /** A stored (UTC) timestamp in the display timezone. */
    public static function dateTime(?CarbonInterface $value, string $format = 'M j, Y H:i'): ?string
    {
        if (! $value) {
            return null;
        }

        $timezone = (string) (config('app.display_timezone') ?: config('app.timezone', 'UTC'));

        return $value->copy()->setTimezone($timezone)->format($format);
    }

    /**
     * @param  array<int, string | Htmlable | null>  $parts
     */
    protected static function join(array $parts): string
    {
        return collect($parts)
            ->filter(fn ($part): bool => $part instanceof Htmlable || filled($part))
            ->map(fn ($part): string => $part instanceof Htmlable ? $part->toHtml() : e((string) $part))
            ->implode(' · ');
    }
}
