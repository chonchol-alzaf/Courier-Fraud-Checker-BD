<?php

namespace Alzaf\BdCourier\Tests\Unit;

use Alzaf\BdCourier\Services\Parcel\PathaoService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class PathaoParcelAuthenticationTest extends TestCase
{
    private Factory $http;

    private object $cache;

    /** Isolate HTTP and cache facades so authentication tests never call Pathao or a shared cache. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->cache = new class
        {
            public array $values = [];

            /** Read a local token so tests can distinguish reuse from a new issue-token request. */
            public function get(string $key): mixed
            {
                return $this->values[$key] ?? null;
            }

            /** Record a token without depending on a Laravel application or cache driver. */
            public function put(string $key, mixed $value, mixed $ttl): void
            {
                $this->values[$key] = $value;
            }

            /** Remove a rejected token so the next request must authenticate again. */
            public function forget(string $key): void
            {
                unset($this->values[$key]);
            }
        };

        Http::swap($this->http);
        Cache::swap($this->cache);
    }

    /** Release facade instances so another unit test cannot inherit these fake credentials or responses. */
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    /** Distinct merchant credentials and API URLs must never share a cached bearer token. */
    public function test_tokens_are_scoped_to_account_and_api_url(): void
    {
        $this->cache->values['pathao:access_token'] = 'legacy-token';
        $issued = 0;
        $bearers = [];
        $this->http->fake(function (Request $request) use (&$issued, &$bearers) {
            if (str_ends_with($request->url(), '/issue-token')) {
                return Factory::response(['access_token' => 'token-'.++$issued, 'expires_in' => 900]);
            }

            $bearers[] = $request->header('Authorization')[0] ?? null;

            return Factory::response(['data' => []]);
        });

        $first = $this->service('merchant-a');
        $this->request($first);
        $this->request($first);
        $this->request($this->service('merchant-b'));
        $this->request($this->service('merchant-a', 'https://courier-api-sandbox.pathao.com'));

        $this->assertSame(3, $issued);
        $this->assertSame(['Bearer token-1', 'Bearer token-1', 'Bearer token-2', 'Bearer token-3'], $bearers);
        $this->assertCount(4, $this->cache->values);
        $this->assertSame('legacy-token', $this->cache->values['pathao:access_token']);
    }

    /** A rejected cached token should be replaced and the same request retried exactly once. */
    public function test_unauthorized_response_refreshes_token_and_retries_once(): void
    {
        $issued = 0;
        $bearers = [];
        $payloads = [];
        $this->http->fake(function (Request $request) use (&$issued, &$bearers, &$payloads) {
            if (str_ends_with($request->url(), '/issue-token')) {
                return Factory::response(['access_token' => 'token-'.++$issued, 'expires_in' => 900]);
            }

            $bearers[] = $request->header('Authorization')[0] ?? null;
            $payloads[] = $request->data();

            return count($bearers) === 1
                ? Factory::response(['message' => 'Unauthorized User'], 401)
                : Factory::response(['data' => ['consignment_id' => 'P-123']]);
        });

        $response = $this->request($this->service());

        $this->assertSame(200, $response->status());
        $this->assertSame(2, $issued);
        $this->assertSame(['Bearer token-1', 'Bearer token-2'], $bearers);
        $this->assertSame([['store_id' => '390553'], ['store_id' => '390553']], $payloads);
        $this->assertSame(['token-2'], array_values($this->cache->values));
        $this->http->assertSentCount(4);
    }

    /** A second authorization failure must return to the caller instead of creating an unbounded retry loop. */
    public function test_second_unauthorized_response_is_not_retried(): void
    {
        $this->http->fake(function (Request $request) {
            return str_ends_with($request->url(), '/issue-token')
                ? Factory::response(['access_token' => 'invalid-token', 'expires_in' => 900])
                : Factory::response(['message' => 'Unauthorized User'], 401);
        });

        $this->assertSame(401, $this->request($this->service())->status());
        $this->http->assertSentCount(4);
    }

    /** Build the package client with explicit credentials because its constructor expects an application config. */
    private function service(string $username = 'merchant-a', string $baseUrl = 'https://api-hermes.pathao.com'): PathaoService
    {
        $reflection = new ReflectionClass(PathaoService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        foreach (['username' => $username, 'password' => 'password', 'base_url' => $baseUrl, 'client_id' => 'client', 'client_secret' => 'secret'] as $name => $value) {
            $reflection->getProperty($name)->setValue($service, $value);
        }

        return $service;
    }

    /** Exercise the common authenticated request path used by parcel booking and store reads. */
    private function request(PathaoService $service): Response
    {
        return (new ReflectionMethod(PathaoService::class, 'authorizedJsonRequest'))
            ->invoke($service, 'post', '/aladdin/api/v1/orders', ['store_id' => '390553']);
    }
}
