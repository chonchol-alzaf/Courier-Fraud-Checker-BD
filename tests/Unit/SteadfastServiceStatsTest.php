<?php

namespace Alzaf\BdCourier\Tests\Unit;

use Alzaf\BdCourier\Services\FraudCheck\SteadfastService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SteadfastServiceStatsTest extends TestCase
{
    public function test_counts_become_delivery_stats(): void
    {
        $stats = SteadfastService::statsFromPayload(['total_delivered' => '3', 'total_cancelled' => 1]);

        $this->assertSame([3, 1, 4, 75.0], [$stats['success'], $stats['cancel'], $stats['total'], $stats['success_rate']]);
    }

    public function test_a_real_zero_is_a_new_customer(): void
    {
        $stats = SteadfastService::statsFromPayload(['total_delivered' => 0, 'total_cancelled' => 0]);

        $this->assertSame(0, $stats['total']);
        $this->assertArrayNotHasKey('error', $stats);
    }

    #[DataProvider('unusablePayloads')]
    public function test_anything_else_is_an_error_and_not_zero_parcels(mixed $payload): void
    {
        $this->assertSame(['error' => 'Unexpected response from the courier'], SteadfastService::statsFromPayload($payload));
    }

    public static function unusablePayloads(): array
    {
        return [
            'html page' => [null],
            'text' => ['Unauthenticated'],
            'error body' => [['message' => 'Too many requests']],
            'half the counts' => [['total_delivered' => 4]],
            'null counts' => [['total_delivered' => null, 'total_cancelled' => null]],
        ];
    }
}
