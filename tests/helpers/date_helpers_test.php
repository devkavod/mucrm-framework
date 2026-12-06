<?php

namespace MUCRM\Tests\helpers;

use DateTimeImmutable;
use MUCRM\engine\date_time\time;
use PHPUnit\Framework\TestCase;

class date_helpers_test extends TestCase
{
    public function test_now_returns_fluent_time(): void
    {
        $now = now();

        $this->assertInstanceOf(time::class, $now);
        $this->assertEqualsWithDelta(time(), $now->getTimestamp(), 2);

        $this->assertSame(now()->add_days(7)->format('Y-m-d'), date('Y-m-d', strtotime('+7 days')));
        $this->assertSame(now()->sub_hours(2)->format('Y-m-d H'), date('Y-m-d H', strtotime('-2 hours')));
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#', now()->format('d/m/Y H:i'));
    }

    public function test_now_accepts_timezone_string(): void
    {
        $this->assertSame('UTC', now('UTC')->getTimezone()->getName());
    }

    public function test_today_yesterday_tomorrow(): void
    {
        $this->assertSame(date('Y-m-d 00:00:00'), today()->format('Y-m-d H:i:s'));
        $this->assertSame(date('Y-m-d 00:00:00', strtotime('-1 day')), yesterday()->format('Y-m-d H:i:s'));
        $this->assertSame(date('Y-m-d 00:00:00', strtotime('+1 day')), tomorrow()->format('Y-m-d H:i:s'));
    }

    public function test_carbon_parses_values(): void
    {
        $this->assertSame('2025-02-15 08:30:00', carbon('2025-02-15 08:30:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2025-02-15', carbon(new DateTimeImmutable('2025-02-15'))->format('Y-m-d'));
        $this->assertSame(1700000000, carbon(1700000000)->getTimestamp());
        $this->assertSame(1700000000, carbon('1700000000')->getTimestamp());
        $this->assertInstanceOf(time::class, carbon());
    }

    public function test_carbon_returns_null_for_invalid_values(): void
    {
        $this->assertNull(carbon('não é data'));
        $this->assertNull(carbon(''));
        $this->assertNull(carbon([]));
    }

    public function test_timestamp(): void
    {
        $this->assertEqualsWithDelta(time(), timestamp(), 2);
        $this->assertSame(strtotime('2025-01-01 00:00:00'), timestamp('2025-01-01'));
        $this->assertNull(timestamp('inválido'));
    }

    public function test_diff_for_humans(): void
    {
        $this->assertSame('há 3 dias', diff_for_humans(date('Y-m-d H:i:s', strtotime('-3 days'))));
        $this->assertSame('ontem', diff_for_humans(date('Y-m-d H:i:s', strtotime('-1 day -1 hour'))));
        $this->assertSame('agora mesmo', diff_for_humans(now()));
        $this->assertSame('', diff_for_humans('inválido'));
    }

    public function test_format_date_and_current_time(): void
    {
        $this->assertSame('15/02/2025', format_date('2025-02-15 08:30:00'));
        $this->assertSame('08:30', format_date('2025-02-15 08:30:00', 'H:i'));
        $this->assertSame('', format_date('inválido'));
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2}$/', current_time());
        $this->assertSame(date('Y'), current_time('Y'));
    }
}
