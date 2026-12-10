<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Tests;

use PHPUnit\Framework\TestCase;
use Paymenter\Extensions\Servers\VeloRDP\Support\ApiClient;
use Paymenter\Extensions\Servers\VeloRDP\Support\ApiException;

final class ApiClientTest extends TestCase
{
    private const TOKEN = 'velo_TestToken_abc-123';

    /** @var FakeTransport */
    private $http;

    /** @var array<int, array{action: string, request: mixed, response: string}> */
    private $logged = [];

    protected function setUp(): void
    {
        $this->http = new FakeTransport();
        $this->logged = [];
    }

    private function client(string $host = ''): ApiClient
    {
        $logger = function (string $action, $request, string $response): void {
            $this->logged[] = ['action' => $action, 'request' => $request, 'response' => $response];
        };
        return new ApiClient(self::TOKEN, $host, $this->http, $logger);
    }

    public function testBaseUrlDefaultsToVeloRdp(): void
    {
        $this->assertSame('https://velordp.cloud/api/v1', ApiClient::baseUrl(''));
        $this->assertSame('https://velordp.cloud/api/v1', ApiClient::baseUrl('velordp.cloud'));
        $this->assertSame('https://velordp.cloud/api/v1', ApiClient::baseUrl('https://velordp.cloud/'));
        $this->assertSame('https://velordp.cloud/api/v1', ApiClient::baseUrl('https://VeloRDP.cloud/api/v1/'));
        $this->assertSame('https://staging.example.com:8443/api/v1', ApiClient::baseUrl('staging.example.com:8443'));
    }

    public function testBaseUrlRefusesPlainHttp(): void
    {
        $this->expectException(ApiException::class);
        ApiClient::baseUrl('http://velordp.cloud');
    }

    public function testTokenMustLookLikeAVeloToken(): void
    {
        try {
            new ApiClient('not-a-token', '', $this->http);
            $this->fail('A malformed token was accepted.');
        } catch (ApiException $e) {
            $this->assertSame('invalid_token_format', $e->getErrorCode());
            $this->assertCount(0, $this->http->requests, 'Nothing may be sent with a bad token.');
        }
    }

    public function testEveryCallSendsTheBearerTokenAndJsonHeaders(): void
    {
        $this->http->respond(200, ['balance' => ['cents' => 1250, 'amount' => 12.5, 'currency' => 'EUR', 'locked' => false]]);
        $result = $this->client()->balance();

        $req = $this->http->last();
        $this->assertSame('GET', $req['method']);
        $this->assertSame('https://velordp.cloud/api/v1/balance', $req['url']);
        $this->assertSame('Bearer ' . self::TOKEN, $req['headers']['Authorization']);
        $this->assertSame('application/json', $req['headers']['Accept']);
        $this->assertStringStartsWith('VeloRDP-Paymenter/', $req['headers']['User-Agent']);
        $this->assertArrayNotHasKey('Content-Type', $req['headers']);
        $this->assertArrayNotHasKey('Idempotency-Key', $req['headers']);
        $this->assertNull($req['body']);
        $this->assertSame(1250, $result['balance']['cents']);
    }

    public function testCreateOrderSendsTheIdempotencyKeyAndNeverADryRun(): void
    {
        $this->http->respond(201, ['order' => ['id' => 'ord-1', 'servers' => []], 'pricing' => ['totalCents' => 810]]);
        $body = ['planId' => 'kvm-basic', 'billingCycle' => 'monthly', 'os' => 'ubuntu-24.04', 'dryRun' => true];
        $result = $this->client()->createOrder($body, 'whmcs-1a2b3c4d-svc-15-create-1');

        $req = $this->http->last();
        $this->assertSame('POST', $req['method']);
        $this->assertSame('https://velordp.cloud/api/v1/orders', $req['url']);
        $this->assertSame('whmcs-1a2b3c4d-svc-15-create-1', $req['headers']['Idempotency-Key']);
        $this->assertSame('application/json', $req['headers']['Content-Type']);
        $this->assertSame(['planId' => 'kvm-basic', 'billingCycle' => 'monthly', 'os' => 'ubuntu-24.04'], $this->http->lastJson());
        $this->assertSame('ord-1', $result['order']['id']);
    }

    public function testPriceOrderIsADryRunWithoutKey(): void
    {
        $this->http->respond(200, ['dryRun' => true, 'pricing' => ['totalCents' => 810], 'balance' => ['cents' => 5000, 'coversIt' => true]]);
        $this->client()->priceOrder(['planId' => 'kvm-basic']);

        $this->assertSame(['planId' => 'kvm-basic', 'dryRun' => true], $this->http->lastJson());
        $this->assertArrayNotHasKey('Idempotency-Key', $this->http->last()['headers']);
    }

    public function testServerPathsAreEncoded(): void
    {
        $this->http->respond(200, ['server' => ['id' => 'x'], 'status' => null]);
        $this->client()->getServer('a b/../c');
        $this->assertSame('https://velordp.cloud/api/v1/servers/a%20b%2F..%2Fc', $this->http->last()['url']);
    }

    public function testListServersBuildsTheQuery(): void
    {
        $this->http->respond(200, ['servers' => []]);
        $this->client()->listServers(['clientLabel' => 'WHMCS #15 Jane', 'status' => 'active']);
        $this->assertSame('https://velordp.cloud/api/v1/servers?clientLabel=WHMCS%20%2315%20Jane&status=active', $this->http->last()['url']);
    }

    public function testExtendUpgradePowerReinstallAndLabelBodies(): void
    {
        $client = $this->client();

        $this->http->respond(200, ['extension' => ['months' => 3]]);
        $client->extend('srv-1', 3, 'key-renew');
        $this->assertSame('https://velordp.cloud/api/v1/servers/srv-1/extend', $this->http->last()['url']);
        $this->assertSame(['months' => 3], $this->http->lastJson());
        $this->assertSame('key-renew', $this->http->last()['headers']['Idempotency-Key']);

        $this->http->respond(200, ['upgrade' => []]);
        $client->upgrade('srv-1', ['planId' => 'kvm-plus'], 'key-up');
        $this->assertSame(['planId' => 'kvm-plus'], $this->http->lastJson());

        $this->http->respond(200, ['upgrade' => []]);
        $client->upgrade('srv-1', ['size' => ['vcpu' => '4', 'ramGb' => 8, 'storageGb' => 100]], 'key-up2');
        $this->assertSame(['size' => ['vcpu' => 4, 'ramGb' => 8, 'storageGb' => 100]], $this->http->lastJson());

        $this->http->respond(200, ['ok' => true, 'action' => 'reboot']);
        $client->power('srv-1', 'reboot');
        $this->assertSame(['action' => 'reboot'], $this->http->lastJson());
        $this->assertArrayNotHasKey('Idempotency-Key', $this->http->last()['headers']);

        $this->http->respond(200, ['ok' => true, 'status' => 'active', 'credentials' => ['username' => 'root', 'password' => 'p']]);
        $result = $client->reinstall('srv-1', 'debian-12');
        $this->assertSame(['os' => 'debian-12'], $this->http->lastJson());
        $this->assertSame(ApiClient::REINSTALL_TIMEOUT, $this->http->last()['timeout']);
        $this->assertSame('p', $result['credentials']['password']);

        $this->http->respond(200, ['server' => ['clientLabel' => null]]);
        $client->setClientLabel('srv-1', null);
        $this->assertSame('PATCH', $this->http->last()['method']);
        $this->assertSame('{"clientLabel":null}', $this->http->last()['body']);

        $this->http->respond(200, ['ok' => true, 'status' => 'terminated', 'billing' => 'none']);
        $client->deleteServer('srv-1');
        $this->assertSame('DELETE', $this->http->last()['method']);
    }

    public function testUnknownPowerActionIsRefusedBeforeSending(): void
    {
        $this->expectException(ApiException::class);
        try {
            $this->client()->power('srv-1', 'shutdown');
        } finally {
            $this->assertCount(0, $this->http->requests);
        }
    }

    public function testApiErrorsBecomeExceptionsWithCodeAndMessage(): void
    {
        $this->http->respond(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'Your balance is €3.20, which does not cover €9.00.']]);
        try {
            $this->client()->createOrder(['planId' => 'kvm-basic'], 'k1');
            $this->fail('No exception.');
        } catch (ApiException $e) {
            $this->assertSame(402, $e->getStatus());
            $this->assertSame('insufficient_balance', $e->getErrorCode());
            $this->assertSame('Your balance is €3.20, which does not cover €9.00.', $e->getMessage());
            $this->assertFalse($e->isNotFound());
        }
    }

    public function testRateLimitCarriesRetryAfter(): void
    {
        $this->http->respond(429, ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.']], ['retry-after' => '42']);
        try {
            $this->client()->catalog();
            $this->fail('No exception.');
        } catch (ApiException $e) {
            $this->assertSame('rate_limited', $e->getErrorCode());
            $this->assertSame(42, $e->getRetryAfter());
        }
    }

    public function testNonJsonErrorPageIsReportedByStatus(): void
    {
        $this->http->respond(502, '<html>Bad gateway</html>');
        try {
            $this->client()->catalog();
            $this->fail('No exception.');
        } catch (ApiException $e) {
            $this->assertSame(502, $e->getStatus());
            $this->assertSame('http_502', $e->getErrorCode());
        }
    }

    public function testNotFoundIsRecognised(): void
    {
        $this->http->respond(404, ['error' => ['code' => 'not_found', 'message' => 'Server not found.']]);
        try {
            $this->client()->getServer('gone');
            $this->fail('No exception.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isNotFound());
        }
    }

    public function testNetworkFailuresPassThrough(): void
    {
        $this->http->fail(new ApiException('Could not reach VeloRDP.'));
        try {
            $this->client()->balance();
            $this->fail('No exception.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isNetworkError());
        }
        $this->assertCount(1, $this->logged);
    }

    public function testTheLogNeverHoldsTheToken(): void
    {
        $this->http->respond(201, ['order' => ['id' => 'ord-1']]);
        $this->client()->createOrder(['planId' => 'kvm-basic'], 'k2');

        $this->assertCount(1, $this->logged);
        $this->assertSame('POST /orders', $this->logged[0]['action']);
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->logged));
        $this->assertSame('k2', $this->logged[0]['request']['idempotencyKey']);
    }

    public function testTheNewRootPasswordNeverReachesTheLog(): void
    {
        $password = 'Xq7/"example-9Lm';
        $this->http->respond(200, ['ok' => true, 'status' => 'active', 'credentials' => ['username' => 'root', 'password' => $password]]);
        $result = $this->client()->reinstall('srv-1', 'debian-12');

        $this->assertSame($password, $result['credentials']['password'], 'The caller still gets the password.');
        $this->assertCount(1, $this->logged);
        $this->assertStringNotContainsString('example-9Lm', $this->logged[0]['response']);
        $this->assertStringContainsString('********', $this->logged[0]['response']);
    }

    public function testAThrowingLoggerNeverBreaksACall(): void
    {
        $client = new ApiClient(self::TOKEN, '', $this->http, static function (): void {
            throw new \RuntimeException('log full');
        });
        $this->http->respond(200, ['balance' => ['cents' => 1]]);
        $this->assertSame(1, $client->balance()['balance']['cents']);
    }
}
