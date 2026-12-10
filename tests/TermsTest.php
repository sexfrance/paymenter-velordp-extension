<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Tests;

use PHPUnit\Framework\TestCase;
use Paymenter\Extensions\Servers\VeloRDP\Support\Terms;

final class TermsTest extends TestCase
{
    public function testBillingCycleNames(): void
    {
        $this->assertSame(1, Terms::monthsForCycle('Monthly'));
        $this->assertSame(3, Terms::monthsForCycle('Quarterly'));
        $this->assertSame(6, Terms::monthsForCycle('Semi-Annually'));
        $this->assertSame(12, Terms::monthsForCycle('Annually'));
        $this->assertSame(24, Terms::monthsForCycle('Biennially'));
        $this->assertSame(36, Terms::monthsForCycle('Triennially'));
        $this->assertNull(Terms::monthsForCycle('Free Account'));
        $this->assertNull(Terms::monthsForCycle('One Time'));
    }

    public function testPaymenterUnits(): void
    {
        $this->assertSame(3, Terms::monthsForUnit('month', 3));
        $this->assertSame(24, Terms::monthsForUnit('year', 2));
        $this->assertNull(Terms::monthsForUnit('week', 1));
        $this->assertNull(Terms::monthsForUnit('day', 30));
        $this->assertNull(Terms::monthsForUnit('month', 0));
    }

    public function testCycleIds(): void
    {
        $this->assertSame('monthly', Terms::cycleIdForMonths(1));
        $this->assertSame('quarterly', Terms::cycleIdForMonths(3));
        $this->assertSame('custom-6', Terms::cycleIdForMonths(6));
        $this->assertSame('annually', Terms::cycleIdForMonths(12));
    }

    public function testCycleIdRefusesTermsVeloRdpDoesNotSell(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Terms::cycleIdForMonths(13);
    }

    public function testSplitKeepsEveryPartAtMostTwelveMonths(): void
    {
        $this->assertSame([1], Terms::split(1));
        $this->assertSame([6], Terms::split(6));
        $this->assertSame([12, 12], Terms::split(24));
        $this->assertSame([12, 12, 12], Terms::split(36));
        $this->assertSame([12, 3], Terms::split(15));
        $this->assertSame([], Terms::split(0));
    }

    public function testIdempotencyKeysAreStableAndValid(): void
    {
        $key = Terms::idempotencyKey('whmcs', 'ab12cd34', 'svc', 15, 'renew', '2027-01-15', 1, 0);
        $this->assertSame('whmcs-ab12cd34-svc-15-renew-2027-01-15-1-0', $key);
        $this->assertSame($key, Terms::idempotencyKey('whmcs', 'ab12cd34', 'svc', 15, 'renew', '2027-01-15', 1, 0));
        $this->assertNotSame($key, Terms::idempotencyKey('whmcs', 'ab12cd34', 'svc', 15, 'renew', '2027-02-15', 1, 0));
        $this->assertMatchesRegularExpression('/^[\x21-\x7e]{1,200}$/', $key);
    }

    public function testIdempotencyKeysReplaceSpacesAndStayUnderTheLimit(): void
    {
        $this->assertSame('a_b-c', Terms::idempotencyKey('a b', 'c'));
        $long = Terms::idempotencyKey(str_repeat('x', 300));
        $this->assertSame(200, strlen($long));
        $this->assertNotSame($long, Terms::idempotencyKey(str_repeat('x', 299) . 'y'));
    }

    public function testFingerprintIgnoresSchemeCaseAndSlash(): void
    {
        $a = Terms::fingerprint('https://billing.example.com/');
        $this->assertSame($a, Terms::fingerprint('http://Billing.Example.com'));
        $this->assertSame(8, strlen($a));
        $this->assertNotSame($a, Terms::fingerprint('https://other.example.com/'));
    }

    public function testClientLabelRoundTrip(): void
    {
        $label = Terms::clientLabel('WHMCS', 15, "Jane  Doe\n(Acme Ltd)");
        $this->assertSame('WHMCS #15 Jane Doe (Acme Ltd)', $label);
        $this->assertSame(15, Terms::serviceIdFromLabel($label, 'WHMCS'));
        $this->assertSame(15, Terms::serviceIdFromLabel('WHMCS #15', 'WHMCS'));
        $this->assertNull(Terms::serviceIdFromLabel('WHMCS #15x', 'WHMCS'));
        $this->assertNull(Terms::serviceIdFromLabel('Other #15 Jane', 'WHMCS'));
        $this->assertNull(Terms::serviceIdFromLabel(null, 'WHMCS'));
        $this->assertSame('Paymenter #7', Terms::clientLabel('', 7));
    }

    public function testClientLabelIsAtMost80Characters(): void
    {
        $label = Terms::clientLabel('Shop', 123456, str_repeat('Long Name ', 20));
        $this->assertLessThanOrEqual(80, mb_strlen($label, 'UTF-8'));
        $this->assertSame(123456, Terms::serviceIdFromLabel($label, 'Shop'));
    }
}
