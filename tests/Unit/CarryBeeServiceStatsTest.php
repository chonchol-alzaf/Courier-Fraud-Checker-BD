<?php

namespace Alzaf\BdCourier\Tests\Unit;

use Alzaf\BdCourier\Services\FraudCheck\CarryBeeService;
use PHPUnit\Framework\TestCase;

class CarryBeeServiceStatsTest extends TestCase
{
    public function test_orders_become_delivery_stats(): void
    {
        $stats = CarryBeeService::statsFromResponse(200, ['total_order' => 4, 'cancelled_order' => 1]);

        $this->assertSame([3, 1, 4, 75.0], [$stats['success'], $stats['cancel'], $stats['total'], $stats['success_rate']]);
    }

    public function test_a_phone_carrybee_does_not_know_has_no_parcels(): void
    {
        $stats = CarryBeeService::statsFromResponse(404, null);

        $this->assertArrayNotHasKey('error', $stats);
        $this->assertSame(0, $stats['total']);
        $this->assertSame('new_customer', $stats['risk_level']);
    }

    public function test_any_other_failure_stays_an_error(): void
    {
        $this->assertSame(
            ['error' => 'Failed to retrieve customer data', 'status' => 400],
            CarryBeeService::statsFromResponse(400, ['total_order' => 9])
        );
    }
}
