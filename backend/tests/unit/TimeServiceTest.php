<?php

namespace Tests\Unit;

use App\Libraries\TimeService;
use Tests\Support\Fase1TestCase;

/**
 * BR-01 Waktu: UTC storage and the group's timezone for "today".
 *
 * @internal
 */
final class TimeServiceTest extends Fase1TestCase
{
    public function testTodayFollowsTheGroupTimezone(): void
    {
        // 2027-01-05 16:30 UTC.
        TimeService::freeze('2027-01-05 16:30:00');

        $this->assertSame('2027-01-05', TimeService::today('Asia/Jakarta'));
        $this->assertSame('2027-01-06', TimeService::today('Asia/Makassar'));
        $this->assertSame('2027-01-06', TimeService::today('Asia/Jayapura'));
    }

    public function testStorageIsAlwaysUtc(): void
    {
        TimeService::freeze('2027-01-05 16:30:00');

        $this->assertSame('2027-01-05 16:30:00', TimeService::toStorage(TimeService::now()));
    }

    public function testLocalDateConvertsFromUtc(): void
    {
        $moment = TimeService::fromStorage('2027-01-05 16:30:00');

        $this->assertSame('2027-01-05', TimeService::localDate($moment, 'Asia/Jakarta'));
        $this->assertSame('2027-01-06', TimeService::localDate($moment, 'Asia/Jayapura'));
    }

    public function testAddDaysCrossesMonthAndYearBoundaries(): void
    {
        $this->assertSame('2027-01-01', TimeService::addDays('2026-12-31', 1));
        $this->assertSame('2026-12-31', TimeService::addDays('2027-01-01', -1));
        $this->assertSame('2027-02-01', TimeService::addDays('2027-01-31', 1));
    }

    public function testDiffDaysCountsWholeDays(): void
    {
        $this->assertSame(6, TimeService::diffDays('2027-01-02', '2027-01-08'));
        $this->assertSame(-6, TimeService::diffDays('2027-01-08', '2027-01-02'));
        $this->assertSame(0, TimeService::diffDays('2027-01-02', '2027-01-02'));
    }

    public function testOnlyTheThreeGroupTimezonesAreAllowed(): void
    {
        $this->assertTrue(TimeService::isAllowedTimezone('Asia/Jakarta'));
        $this->assertTrue(TimeService::isAllowedTimezone('Asia/Makassar'));
        $this->assertTrue(TimeService::isAllowedTimezone('Asia/Jayapura'));
        $this->assertFalse(TimeService::isAllowedTimezone('Asia/Kuala_Lumpur'));
        $this->assertFalse(TimeService::isAllowedTimezone('UTC'));
    }

    public function testFreezeAndUnfreeze(): void
    {
        TimeService::freeze('2027-03-01 00:00:00');
        $this->assertSame('2027-03-01 00:00:00', TimeService::toStorage(TimeService::now()));

        TimeService::unfreeze();
        $this->assertNotSame('2027-03-01 00:00:00', TimeService::toStorage(TimeService::now()));
    }
}
