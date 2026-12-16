<?php

namespace Alzaf\BdCourier\Tests\Unit;

use Alzaf\BdCourier\Services\FraudCheck\CarryBeeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CarryBeeServiceStatsTest extends TestCase
{
    public function test_counts_become_delivery_stats(): void
    {
        $stats = CarryBeeService::statsFromPayload(['total_order' => '4', 'cancelled_order' => 1]);

        $this->assertSame([3, 1, 4, 75.0], [$stats['success'], $stats['cancel'], $stats['total'], $stats['success_rate']]);
    }

    public function test_a_real_zero_is_a_new_customer(): void
    {
        $stats = CarryBeeService::statsFromPayload(['total_order' => 0, 'cancelled_order' => 0]);

        $this->assertSame(0, $stats['total']);
        $this->assertArrayNotHasKey('error', $stats);
    }

    public function test_more_cancels_than_orders_is_capped(): void
    {
        $this->assertSame([0, 2], array_values(array_intersect_key(
            CarryBeeService::statsFromPayload(['total_order' => 2, 'cancelled_order' => 9]), ['success' => 0, 'cancel' => 0])));
    }

    #[DataProvider('unusablePayloads')]
    public function test_anything_else_is_an_error_and_not_zero_parcels(mixed $payload): void
    {
        $this->assertSame(['error' => 'Unexpected response from the courier'], CarryBeeService::statsFromPayload($payload));
    }

    public static function unusablePayloads(): array
    {
        return [
            'no data' => [null],
            'error body' => [['message' => 'Too many requests']],
            'half the counts' => [['total_order' => 4]],
            'null counts' => [['total_order' => null, 'cancelled_order' => null]],
        ];
    }
}
