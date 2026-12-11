<?php

namespace Alzaf\BdCourier\Services\FraudCheck;

use Alzaf\BdCourier\Contracts\FraudCheckServiceInterface;
use Alzaf\BdCourier\Supports\CourierFraudCheckerHelper;
use Alzaf\BdCourier\Supports\DeliveryStatsCalculator;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SteadfastService implements FraudCheckServiceInterface
{
    protected string $email;

    protected string $password;

    protected const BASE_URL = 'https://steadfast.com.bd';

    protected const LOGIN_PAGE = self::BASE_URL.'/login';

    protected const LOGIN_URL = self::BASE_URL.'/login';

    /** Seconds for the whole check (login page, login and lookup together). */
    protected const TIME_BUDGET = 10;

    protected const CONNECT_TIMEOUT = 5;

    protected const LOGIN_FAILED = 'Courier login failed; check the login details.';

    private float $deadline = 0;

    public function __construct()
    {
        CourierFraudCheckerHelper::checkRequiredConfig([
            'bd-courier.steadfast.outgoing.user',
            'bd-courier.steadfast.outgoing.password',
        ]);

        $this->email = config('bd-courier.steadfast.outgoing.user');
        $this->password = config('bd-courier.steadfast.outgoing.password');
    }

    public function getCustomerDeliveryStats(string $phoneNumber): array
    {
        CourierFraudCheckerHelper::validatePhoneNumber($phoneNumber);

        $this->deadline = microtime(true) + self::TIME_BUDGET;
        $cookieJar = new CookieJar;

        // Step 1: login page
        $page = $this->client($cookieJar)->get(self::LOGIN_PAGE);

        if (! $page->successful()) {
            return ['error' => 'Courier login page is not available'];
        }

        preg_match('/name="_token" value="(.*?)"/', $page->body(), $matches);
        $csrf = $matches[1] ?? null;

        if (! $csrf) {
            return ['error' => 'CSRF token not found'];
        }

        // Step 2: login. A refused login redirects back to the login page, so the redirect is read, not followed.
        $login = $this->client($cookieJar)->withoutRedirecting()->asForm()->post(self::LOGIN_URL, [
            '_token' => $csrf,
            'email' => $this->email,
            'password' => $this->password,
        ]);

        if ($this->sentToLogin($login) || (! $login->successful() && ! $login->redirect())) {
            return ['error' => self::LOGIN_FAILED];
        }

        // Step 3: main fraud endpoint
        $result = $this->client($cookieJar)->withoutRedirecting()->get(self::BASE_URL."/user/frauds/check/{$phoneNumber}");

        if ($this->sentToLogin($result) || $result->status() === 401) {
            return ['error' => self::LOGIN_FAILED];
        }

        // Fraud searches have their own small per-account quota; past it Steadfast answers 429.
        if ($result->status() === 429) {
            return ['error' => 'Steadfast search limit reached for this account.'];
        }

        if (! $result->successful()) {

            // fallback endpoint
            $result = $this->client($cookieJar)->withoutRedirecting()->get(self::BASE_URL."/user/consignment/getbyphone/{$phoneNumber}");

            if ($this->sentToLogin($result) || $result->status() === 401) {
                return ['error' => self::LOGIN_FAILED];
            }

            if (! $result->successful()) {
                return ['error' => 'Failed to fetch fraud data'];
            }
        }

        return self::statsFromPayload($result->json());
    }

    /**
     * Since September 2026 Steadfast answers with ratios and a volume band, and the parcel counts are null for
     * most accounts. Counts are used when sent; otherwise the ratio is a rating without parcel totals, like
     * Pathao's. Anything else (an HTML page, an error body) is an error, never "0 parcels".
     */
    public static function statsFromPayload(mixed $data): array
    {
        $data = is_array($data) ? $data : [];
        $delivered = $data['delivered_count'] ?? $data['total_delivered'] ?? null;
        $cancelled = $data['cancelled_count'] ?? $data['total_cancelled'] ?? null;

        if (is_numeric($delivered) && is_numeric($cancelled)) {
            return array_merge([
                'data_type' => 'delivery',
            ], DeliveryStatsCalculator::calculate(max(0, (int) $delivered), max(0, (int) $cancelled)));
        }

        $ratio = $data['delivery_ratio'] ?? null;
        $cancelRatio = $data['cancellation_ratio'] ?? null;
        $volume = $data['volume_range'] ?? null;

        if (! array_key_exists('delivery_ratio', $data) || ($ratio !== null && (! is_numeric($ratio) || $ratio < 0 || $ratio > 100))) {
            return ['error' => 'Unexpected response from the courier'];
        }

        // A ratio over no parcels is not a 0% customer.
        $hasHistory = $ratio !== null && ! (is_numeric($volume) && (float) $volume === 0.0);
        $rate = $hasHistory ? (float) $ratio : null;

        return [
            'data_type' => 'rating',
            'success_rate' => $rate,
            'cancel_rate' => $hasHistory && is_numeric($cancelRatio) ? (float) $cancelRatio : null,
            'risk_level' => DeliveryStatsCalculator::calculateRiskLevel($rate),
            'volume_range' => is_scalar($volume) ? (string) $volume : null,
            'volume_band' => is_string($data['volume_band'] ?? null) ? $data['volume_band'] : null,
        ];
    }

    /**
     * Callers may hold database locks, so all requests of one check share a single time budget.
     *
     * @throws ConnectionException
     */
    private function client(CookieJar $cookieJar): PendingRequest
    {
        $remaining = $this->deadline - microtime(true);

        if ($remaining <= 0) {
            throw new ConnectionException('Steadfast did not answer in time.');
        }

        return Http::withOptions([
            'cookies' => $cookieJar,
            'allow_redirects' => ['max' => 2],
            'timeout' => $remaining,
            'connect_timeout' => min(self::CONNECT_TIMEOUT, $remaining),
        ]);
    }

    private function sentToLogin(Response $response): bool
    {
        if (! $response->redirect()) {
            return false;
        }

        $path = (string) parse_url($response->header('Location'), PHP_URL_PATH);

        return rtrim($path, '/') === '/login';
    }
}
