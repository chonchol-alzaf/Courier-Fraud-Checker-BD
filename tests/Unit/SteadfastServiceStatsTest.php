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

    /** The reply documented in Steadfast's own Laravel package (2.1, November 2026): ratios, counts hidden. */
    public function test_a_ratio_reply_without_counts_is_a_rating(): void
    {
        $stats = SteadfastService::statsFromPayload([
            'status' => 200, 'phone' => '01700000000', 'score' => null, 'level' => null, 'reasons' => [],
            'scoring_disabled' => true, 'doubtful_reports' => false, 'total_reports' => 0,
            'delivery_ratio' => 50, 'cancellation_ratio' => 50, 'return_ratio' => 50,
            'volume_band' => 'low', 'volume_range' => '2',
            'delivered_count' => null, 'cancelled_count' => null, 'fraud_categories' => [],
        ]);

        $this->assertSame([
            'data_type' => 'rating',
            'success_rate' => 50.0,
            'cancel_rate' => 50.0,
            'risk_level' => 'warning',
            'volume_range' => '2',
            'volume_band' => 'low',
        ], $stats);
    }

    /** Replies of the merchant panel's `/user/consignment/getbyphone/{phone}`, recorded 2026-12-12. */
    public function test_panel_replies_with_volume_keep_their_ratio_even_at_zero(): void
    {
        $risky = SteadfastService::statsFromPayload([
            'con' => null, 'delivery_ratio' => 9, 'cancellation_ratio' => 90, 'volume_band' => 'medium', 'volume_range' => '10+',
            'delivered_count' => null, 'cancelled_count' => null, 'fraud_reports' => 4,
        ]);
        $allCancelled = SteadfastService::statsFromPayload([
            'con' => null, 'delivery_ratio' => 0, 'cancellation_ratio' => 100, 'volume_band' => 'low', 'volume_range' => '5',
            'delivered_count' => null, 'cancelled_count' => null, 'fraud_reports' => 0,
        ]);

        $this->assertSame([9.0, 'reject', '10+'], [$risky['success_rate'], $risky['risk_level'], $risky['volume_range']]);
        $this->assertSame([0.0, 100.0, 'reject'], [$allCancelled['success_rate'], $allCancelled['cancel_rate'], $allCancelled['risk_level']]);
    }

    public function test_counts_are_used_when_steadfast_sends_them_with_the_ratios(): void
    {
        $stats = SteadfastService::statsFromPayload(['delivery_ratio' => 75, 'delivered_count' => 3, 'cancelled_count' => 1]);

        $this->assertSame(['delivery', 3, 1, 4], [$stats['data_type'], $stats['success'], $stats['cancel'], $stats['total']]);
    }

    public function test_a_ratio_over_no_parcels_is_a_new_customer_not_a_zero_percent_one(): void
    {
        foreach ([['delivery_ratio' => 0, 'volume_range' => '0'], ['delivery_ratio' => null, 'volume_range' => null]] as $payload) {
            $stats = SteadfastService::statsFromPayload($payload);

            $this->assertNull($stats['success_rate']);
            $this->assertSame('new_customer', $stats['risk_level']);
        }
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
            'search limit body' => [['error' => 'Rate limit exceeded. You have reached your maximum allowed searches.', 'limit' => 18, 'current' => 18]],
            'ratio out of range' => [['delivery_ratio' => 250]],
            'half the counts' => [['total_delivered' => 4]],
            'null counts' => [['total_delivered' => null, 'total_cancelled' => null]],
        ];
    }
}
