<?php

namespace Tests\Unit;

use App\Support\Numbering\FiscalYear;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class FiscalYearTest extends TestCase
{
    public function test_the_financial_year_follows_the_indian_date_whatever_zone_the_time_is_in(): void
    {
        $utc = new DateTimeZone('UTC');

        // 31 Mar 20:00 UTC is already 1 Apr 01:30 in India.
        $this->assertSame('2728', FiscalYear::code(new DateTimeImmutable('2027-03-31 20:00:00', $utc)));
        $this->assertSame('2627', FiscalYear::code(new DateTimeImmutable('2027-03-31 18:00:00', $utc)));
        $this->assertSame('2627', FiscalYear::code(new DateTimeImmutable('2026-04-01 00:00:00', new DateTimeZone('Asia/Kolkata'))));
        $this->assertSame('2026-27', FiscalYear::label(new DateTimeImmutable('2026-11-30 10:00:00', $utc)));
    }
}
