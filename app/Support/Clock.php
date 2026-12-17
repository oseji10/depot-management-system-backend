<?php

namespace App\Support;

use Carbon\CarbonImmutable;

class Clock
{
    /**
     * A date straight out of the database, written the way every other date in the API is written.
     *
     * MIN() and MAX() hand back a bare "2026-12-17 13:10:00" with nothing to say it is UTC, where a date that has
     * been through a model carries the time zone with it. The browser reads the bare one as local time, so the same
     * moment shows up an hour early beside the dates around it. Putting it through here keeps them in step.
     */
    public static function stamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->toIso8601ZuluString('microsecond');
    }
}
