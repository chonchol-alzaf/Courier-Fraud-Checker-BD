<?php

namespace Alzaf\BdCourier\Services\FraudCheck;

use Alzaf\BdCourier\Contracts\FraudCheckServiceInterface;
use Alzaf\BdCourier\Supports\CourierFraudCheckerHelper;
use Alzaf\BdCourier\Supports\DeliveryStatsCalculator;
use Alzaf\BdCourier\Traits\FraudCheckApiTokenManager;
use Illuminate\Support\Facades\Http;

class CarryBeeService implements FraudCheckServiceInterface
{
    use FraudCheckApiTokenManager;

    protected string $phone;

    protected string $password;

    protected string $tokenCacheKey = 'courier_fraud_checker_bd:carrybee_token';

    protected const LOGIN_URL = 'https://api-merchant.carrybee.com/api/v2/login';

    protected string $successUrl;

    public function __construct()
    {
        // Validate config presence
        CourierFraudCheckerHelper::checkRequiredConfig([
            'bd-courier.carrybee.outgoing.phone',
            'bd-courier.carrybee.outgoing.password',
            'bd-courier.carrybee.outgoing.business_id',
        ]);

        // Load from config
        $this->phone = config('bd-courier.carrybee.outgoing.phone');
        $this->password = config('bd-courier.carrybee.outgoing.password');

        $businessId = config('bd-courier.carrybee.outgoing.business_id');

        $this->successUrl = "https://api-merchant.carrybee.com/api/v2/businesses/{$businessId}/fraud-check/";

        CourierFraudCheckerHelper::validatePhoneNumber($this->phone);
    }

    protected function requestNewToken(): ?string
    {
        $response = Http::timeout(10)->post(self::LOGIN_URL, [
            'phone' => '+88'.$this->phone,
            'password' => $this->password,
        ]);

        if (! $response->successful()) {
            return null;
        }

        return data_get($response->json(), 'data.accessToken');
    }

    public function getCustomerDeliveryStats(string $phoneNumber): array
    {
        CourierFraudCheckerHelper::validatePhoneNumber($phoneNumber);

        $response = $this->requestWithToken(function ($token) use ($phoneNumber) {

            return Http::withToken($token)
                ->get($this->successUrl.$phoneNumber);
        });

        return self::statsFromResponse($response->status(), data_get($response->json(), 'data'));
    }

    /** @param  mixed  $data  the `data` object of the fraud-check response */
    public static function statsFromResponse(int $status, mixed $data): array
    {
        // 404 is CarryBee's answer for a phone it has never delivered to: no history, not a failure.
        if ($status === 404) {
            $data = [];
        } elseif ($status < 200 || $status >= 300) {
            return [
                'error' => 'Failed to retrieve customer data',
                'status' => $status,
            ];
        }

        $total = (int) ($data['total_order'] ?? 0);
        $cancel = (int) ($data['cancelled_order'] ?? 0);
        $cancel = max(0, min($cancel, $total));

        $success = max($total - $cancel, 0);

        $stats = DeliveryStatsCalculator::calculate($success, $cancel);

        return array_merge([
            'data_type' => 'delivery',
        ], $stats);
    }
}
