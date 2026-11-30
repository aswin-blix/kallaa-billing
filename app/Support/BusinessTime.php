<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Kallaa's shops are in India: business dates (the financial year in bill numbers, which day a bill or
 * payment belongs to, day closings) are always Indian Standard Time, whatever app.timezone or the
 * device's clock zone is. resources/js/lib/format.ts has the same zone as BUSINESS_TIME_ZONE.
 */
final class BusinessTime
{
    public const ZONE = 'Asia/Kolkata';

    /** SQL: a timestamptz column as an IST calendar date, e.g. sql('sold_at'). */
    public const SQL_LOCAL_DATE = "(%s AT TIME ZONE 'Asia/Kolkata')::date";

    public static function local(DateTimeInterface $moment): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($moment)->setTimezone(new DateTimeZone(self::ZONE));
    }
}
