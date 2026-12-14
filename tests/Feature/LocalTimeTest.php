<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Product;
use App\Support\LocalTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Timestamps are stored in UTC; the business day is Addis Ababa (UTC+3).
 * Between 21:00 and 24:00 UTC the two calendars disagree, which is where
 * expiry and date filters used to be a day off.
 */
class LocalTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.display_timezone' => 'Africa/Addis_Ababa']);
        // 22:30 UTC on the 14th is 01:30 on the 15th in Addis Ababa.
        Carbon::setTestNow(Carbon::parse('2026-12-14 22:30:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_today_is_the_local_calendar_date(): void
    {
        $this->assertSame('2026-12-15', LocalTime::today()->toDateString());
    }

    public function test_day_bounds_are_the_utc_instants_of_the_local_day(): void
    {
        $this->assertSame(
            ['2026-12-14 21:00:00', '2026-12-15 20:59:59'],
            LocalTime::dayBoundsUtc('2026-12-15')
        );
    }

    public function test_a_lot_dated_yesterday_locally_is_expired_even_though_utc_is_still_that_day(): void
    {
        $product = Product::factory()->create(['quantity' => 10]);
        $yesterday = Batch::factory()->create(['product_id' => $product->id, 'quantity' => 2, 'expiry_date' => '2026-12-14']);
        $today = Batch::factory()->create(['product_id' => $product->id, 'quantity' => 2, 'expiry_date' => '2026-12-15']);

        $this->assertTrue($yesterday->fresh()->isExpired());
        $this->assertFalse($today->fresh()->isExpired());
    }
}
