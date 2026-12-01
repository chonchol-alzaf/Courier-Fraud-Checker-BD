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

    /** Anything but real counts (an HTML page, an error body) is an error, never "0 parcels". */
    public static function statsFromPayload(mixed $data): array
    {
        $delivered = is_array($data) ? ($data['total_delivered'] ?? null) : null;
        $cancelled = is_array($data) ? ($data['total_cancelled'] ?? null) : null;

        if (! is_numeric($delivered) || ! is_numeric($cancelled)) {
            return ['error' => 'Unexpected response from the courier'];
        }

        return array_merge([
            'data_type' => 'delivery',
        ], DeliveryStatsCalculator::calculate(max(0, (int) $delivered), max(0, (int) $cancelled)));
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
