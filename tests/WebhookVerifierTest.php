<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Tests;

use PHPUnit\Framework\TestCase;
use Paymenter\Extensions\Servers\VeloRDP\Support\WebhookVerifier;

final class WebhookVerifierTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';
    private const TIMESTAMP = 1765359000;
    private const BODY = '{"id":"evt_01","type":"server.created","created_at":"2026-12-10T09:30:00.000Z","data":{"serviceId":"6b1d0f4e-2a7c-4e19-b3d5-8f0a9c2e7d41","serviceName":"web-01","clientLabel":"WHMCS #15 Jane Doe"}}';

    /**
     * Made by Node's crypto.createHmac, exactly as VeloRDP signs
     * (lib/notify-channels/webhook.ts signBody), so both sides agree.
     */
    private const SIGNATURE = 'sha256=5bccb6e5603d73a8600ac9f06b606e699cd9647c096a41b6ac561e9f26812192';

    public function testSignMatchesVeloRdp(): void
    {
        $this->assertSame(self::SIGNATURE, WebhookVerifier::sign(self::SECRET, self::TIMESTAMP, self::BODY));
    }

    public function testValidDeliveryIsAccepted(): void
    {
        $this->assertTrue(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP + 10));
    }

    public function testUpperCaseHexIsAccepted(): void
    {
        $upper = 'sha256=' . strtoupper(substr(self::SIGNATURE, 7));
        $this->assertTrue(WebhookVerifier::verify(self::SECRET, $upper, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
    }

    public function testWrongSecretIsRefused(): void
    {
        $this->assertFalse(WebhookVerifier::verify('whsec_other', self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
    }

    public function testChangedBodyIsRefused(): void
    {
        $body = str_replace('web-01', 'web-02', self::BODY);
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, (string) self::TIMESTAMP, $body, self::TIMESTAMP));
    }

    public function testOldOrFutureTimestampsAreRefused(): void
    {
        $this->assertTrue(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP + 300));
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP + 301));
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP - 301));
    }

    public function testTimestampFromAnotherDeliveryIsRefused(): void
    {
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, (string) (self::TIMESTAMP + 1), self::BODY, self::TIMESTAMP));
    }

    public function testMalformedHeadersAreRefused(): void
    {
        $hex = substr(self::SIGNATURE, 7);
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, $hex, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, '', (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, '', self::BODY, self::TIMESTAMP));
        $this->assertFalse(WebhookVerifier::verify(self::SECRET, self::SIGNATURE, '17653590.5', self::BODY, self::TIMESTAMP));
        $this->assertFalse(WebhookVerifier::verify('', self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
    }

    public function testVerifyAnyTriesEverySecret(): void
    {
        $this->assertTrue(WebhookVerifier::verifyAny(['whsec_a', self::SECRET], self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
        $this->assertFalse(WebhookVerifier::verifyAny(['whsec_a', 'whsec_b'], self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
        $this->assertFalse(WebhookVerifier::verifyAny([], self::SIGNATURE, (string) self::TIMESTAMP, self::BODY, self::TIMESTAMP));
    }

    public function testParseReadsTheEvent(): void
    {
        $event = WebhookVerifier::parse(self::BODY);
        $this->assertNotNull($event);
        $this->assertSame('evt_01', $event['id']);
        $this->assertSame('server.created', $event['type']);
        $this->assertSame('6b1d0f4e-2a7c-4e19-b3d5-8f0a9c2e7d41', $event['data']['serviceId']);

        $this->assertNull(WebhookVerifier::parse('not json'));
        $this->assertNull(WebhookVerifier::parse('{"type":"test"}'));
        $this->assertSame([], WebhookVerifier::parse('{"id":"e","type":"test"}')['data'] ?? null);
    }
}
