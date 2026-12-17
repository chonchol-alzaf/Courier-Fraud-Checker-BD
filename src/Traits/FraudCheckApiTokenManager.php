<?php

namespace Alzaf\BdCourier\Traits;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

trait FraudCheckApiTokenManager
{
    protected int $tokenCacheMinutes = 50;

    /**
     * Get cached token or fetch new one
     */
    protected function getApiToken(): ?string
    {
        $token = Cache::get($this->tokenCacheKey);

        if ($token) {
            return $token;
        }

        // One login at a time: when the token expires, other requests wait for it instead of all logging in.
        return Cache::lock($this->tokenCacheKey.':login', 15)->block(6, function () {
            $token = Cache::get($this->tokenCacheKey) ?: $this->requestNewToken();

            if ($token) {
                Cache::put(
                    $this->tokenCacheKey,
                    $token,
                    now()->addMinutes($this->tokenCacheMinutes)
                );
            }

            return $token;
        });
    }

    /**
     * Forget cached token
     */
    protected function forgetApiToken(): void
    {
        Cache::forget($this->tokenCacheKey);
    }

    /**
     * Execute API request with token auto refresh
     */
    protected function requestWithToken(callable $callback)
    {
        // Retry a rejected token only: a courier that does not answer is not asked twice.
        return retry(2, function () use ($callback) {

            $token = $this->getApiToken();

            if (! $token) {
                throw new \Exception('Failed to obtain API token');
            }

            $response = $callback($token);

            if ($response->status() === 401) {
                $this->forgetApiToken();
                throw new \Exception('Token expired');
            }

            return $response;

        }, 200, fn (\Throwable $e) => ! $e instanceof ConnectionException && ! $e instanceof LockTimeoutException);
    }

    /**
     * Child service must implement this
     */
    abstract protected function requestNewToken(): ?string;
}
