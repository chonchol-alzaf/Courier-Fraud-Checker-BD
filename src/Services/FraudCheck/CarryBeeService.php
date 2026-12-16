<?php

namespace Alzaf\BdCourier\Services\FraudCheck;

use Alzaf\BdCourier\Contracts\FraudCheckServiceInterface;
use Alzaf\BdCourier\Supports\CourierFraudCheckerHelper;
use Alzaf\BdCourier\Supports\DeliveryStatsCalculator;
use Alzaf\BdCourier\Traits\FraudCheckApiTokenManager;
use Illuminate\Http\Client\ConnectionException;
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

        // CarryBee moved the lookup (the old /fraud-check/{phone} path answers 400 "Invalid path", seen 2026-12-04).
        $this->successUrl = "https://api-merchant.carrybee.com/api/v2/businesses/{$businessId}/customers/fraud-check?phone=";

        CourierFraudCheckerHelper::validatePhoneNumber($this->phone);
    }

    protected function requestNewToken(): ?string
    {
        $response = Http::connectTimeout(5)->timeout(10)->post(self::LOGIN_URL, [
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

        try {
            // Callers may hold database locks meanwhile, so the lookup gets a short budget.
            $response = $this->requestWithToken(fn ($token) => Http::withToken($token)->acceptJson()
                ->connectTimeout(5)->timeout(10)->get($this->successUrl.$phoneNumber));
        } catch (ConnectionException) {
            return ['error' => 'Courier did not answer in time'];
        }

        // An unknown phone is 404 "Customer not found" (seen 2026-12-13): no history, not a failure.
        if ($response->status() === 404) {
            return ['data_type' => 'delivery'] + DeliveryStatsCalculator::calculate(0, 0);
        }

        if (! $response->successful()) {
            return [
                'error' => 'Failed to retrieve customer data',
                'status' => $response->status(),
            ];
        }

        return self::statsFromPayload(data_get($response->json(), 'data'));
    }

    /** Both counts must be numbers; any other reply is an error, never read as 0 parcels (a new customer). */
    public static function statsFromPayload(mixed $data): array
    {
        $total = data_get($data, 'total_order');
        $cancel = data_get($data, 'cancelled_order');
        if (! is_numeric($total) || ! is_numeric($cancel)) {
            return ['error' => 'Unexpected response from the courier'];
        }

        $total = max(0, (int) $total);
        $cancel = max(0, min((int) $cancel, $total));

        return ['data_type' => 'delivery'] + DeliveryStatsCalculator::calculate($total - $cancel, $cancel);
    }
}
