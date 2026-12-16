<?php

namespace Tests\Unit;

use App\Services\RechargeAmountRoute;
use PHPUnit\Framework\TestCase;

class RechargeAmountRouteTest extends TestCase
{
    public function test_exact_denomination_wins_over_a_newer_unrelated_row(): void
    {
        $rows = [
            ['id' => 1, 'api_id' => 8, 'amounts' => '199,239', 'status' => 1],
            ['id' => 2, 'api_id' => 9, 'amounts' => '666,999', 'status' => 1],
        ];

        $this->assertSame(8, RechargeAmountRoute::denominationApi($rows, 239));
        $this->assertSame(9, RechargeAmountRoute::denominationApi($rows, 666));
        $this->assertSame(0, RechargeAmountRoute::denominationApi($rows, 200));
    }

    public function test_inactive_denomination_is_ignored_and_the_newer_exact_row_wins(): void
    {
        $rows = [
            ['id' => 3, 'api_id' => 4, 'amounts' => '239', 'status' => 0],
            ['id' => 4, 'api_id' => 5, 'amounts' => '239.00', 'status' => 1],
            ['id' => 6, 'api_id' => 7, 'amounts' => '239', 'status' => 1],
        ];

        $this->assertSame(7, RechargeAmountRoute::denominationApi($rows, 239));
    }

    public function test_narrow_range_wins_and_the_shared_edge_stays_on_one_side(): void
    {
        $rows = [
            ['id' => 1, 'api_id' => 11, 'from_amount' => 100, 'to_amount' => 499, 'status' => 1],
            ['id' => 2, 'api_id' => 12, 'from_amount' => 500, 'to_amount' => 5000, 'status' => 1],
            ['id' => 3, 'api_id' => 13, 'from_amount' => 200, 'to_amount' => 250, 'status' => 1],
        ];

        $this->assertSame(11, RechargeAmountRoute::rangeApi($rows, 100));
        $this->assertSame(11, RechargeAmountRoute::rangeApi($rows, 499));
        $this->assertSame(12, RechargeAmountRoute::rangeApi($rows, 500));
        $this->assertSame(12, RechargeAmountRoute::rangeApi($rows, 5000));
        $this->assertSame(13, RechargeAmountRoute::rangeApi($rows, 220));
        $this->assertSame(0, RechargeAmountRoute::rangeApi($rows, 99));
        $this->assertSame(0, RechargeAmountRoute::rangeApi($rows, 5001));
    }

    public function test_overlap_helpers_see_a_shared_amount_and_a_shared_edge(): void
    {
        $this->assertTrue(RechargeAmountRoute::sharesDenomination('199, 239', '239.00,666'));
        $this->assertFalse(RechargeAmountRoute::sharesDenomination('199,239', '666'));
        $this->assertTrue(RechargeAmountRoute::rangesOverlap(100, 500, 500, 5000));
        $this->assertFalse(RechargeAmountRoute::rangesOverlap(100, 499, 500, 5000));
    }
}
