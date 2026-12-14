<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Timestamps are stored in UTC, but "today", "this month" and date filters
 * must follow the business day in config('app.display_timezone').
 */
class LocalTime
{
    public static function timezone(): string
    {
        return (string) (config('app.display_timezone') ?: config('app.timezone', 'UTC'));
    }

    /**
     * Today's calendar date in the display timezone, as a midnight Carbon in
     * the app timezone, for comparing with DATE columns such as expiry_date.
     */
    public static function today(): Carbon
    {
        return Carbon::parse(Carbon::now(static::timezone())->toDateString());
    }

    /**
     * The UTC instants at which a local calendar day starts and ends, for
     * filtering UTC timestamp columns such as created_at.
     *
     * @return array{0: string, 1: string}
     */
    public static function dayBoundsUtc(string|\DateTimeInterface $date): array
    {
        $day = Carbon::parse(Carbon::parse($date)->toDateString(), static::timezone());

        return [
            $day->copy()->startOfDay()->utc()->format('Y-m-d H:i:s'),
            $day->copy()->endOfDay()->utc()->format('Y-m-d H:i:s'),
        ];
    }
}
