<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Tests;

use PHPUnit\Framework\TestCase;
use Paymenter\Extensions\Servers\VeloRDP\Support\OrderBuilder;

final class OrderBuilderTest extends TestCase
{
    public function testMinimalOrder(): void
    {
        $this->assertSame(['planId' => 'kvm-basic'], OrderBuilder::build(['planId' => ' kvm-basic ']));
    }

    public function testFullOrderFromConfigOptions(): void
    {
        $body = OrderBuilder::build([
            'planId' => 'lxc-small',
            'billingCycle' => 'quarterly',
            'os' => 'ubuntu-24.04',
            'hostname' => 'Web-01.Example.com',
            'clientLabel' => 'WHMCS #15 Jane Doe',
            'options' => [
                'os|Operating System' => 'debian-12',
                'dedicatedIpv4|Extra IPv4 addresses' => '2',
                'Extra Ports' => 3,
                'extraNvmeGb' => '20',
                'Extra Traffic' => '0',
                'backupSlots' => 1,
                'Unmetered' => '1',
                'managedSupport' => '',
                'Something else' => 'ignored',
            ],
        ]);

        $this->assertSame([
            'planId' => 'lxc-small',
            'billingCycle' => 'quarterly',
            'os' => 'debian-12',
            'hostname' => 'web-01.example.com',
            'addons' => [
                'dedicatedIpv4' => 2,
                'extraNvmeGb' => 20,
                'backupSlots' => 1,
                'extraPortBlocks' => 3,
                'unmeteredTraffic' => true,
            ],
            'clientLabel' => 'WHMCS #15 Jane Doe',
        ], $body);
    }

    public function testDropdownValuesWithLabelsUseTheValue(): void
    {
        $body = OrderBuilder::build(['planId' => 'kvm-basic', 'options' => ['Operating System' => 'rocky-9|Rocky Linux 9']]);
        $this->assertSame('rocky-9', $body['os']);
    }

    public function testDefaultOsIsUsedWhenTheClientPickedNone(): void
    {
        $body = OrderBuilder::build(['planId' => 'kvm-basic', 'os' => 'ubuntu-24.04', 'options' => ['os' => '']]);
        $this->assertSame('ubuntu-24.04', $body['os']);
    }

    public function testInvalidHostnamesAreLeftOutSoVeloRdpMakesOneUp(): void
    {
        foreach (['', 'under_score.example.com', '-start.example.com', 'end-.example.com', 'spa ce', str_repeat('a', 129)] as $bad) {
            $this->assertArrayNotHasKey('hostname', OrderBuilder::build(['planId' => 'kvm-basic', 'hostname' => $bad]), $bad);
        }
        $this->assertSame('vps1', OrderBuilder::build(['planId' => 'kvm-basic', 'hostname' => 'VPS1'])['hostname']);
    }

    public function testCustomPlanNeedsASize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OrderBuilder::build(['planId' => 'kvm-custom']);
    }

    public function testCustomSizeFromSettingsAndOptions(): void
    {
        $body = OrderBuilder::build(['planId' => 'kvm-custom', 'custom' => '2, 4, 50']);
        $this->assertSame(['vcpu' => 2, 'ramGb' => 4, 'storageGb' => 50], $body['custom']);

        $body = OrderBuilder::build(['planId' => 'kvm-custom', 'custom' => '2,4,50', 'options' => ['RAM' => '8', 'Disk' => '80']]);
        $this->assertSame(['vcpu' => 2, 'ramGb' => 8, 'storageGb' => 80], $body['custom']);

        $body = OrderBuilder::build(['planId' => 'vds-custom', 'options' => ['vcpu' => 4, 'ramGb' => 8, 'storageGb' => 120]]);
        $this->assertSame(['vcpu' => 4, 'ramGb' => 8, 'storageGb' => 120], $body['custom']);
    }

    public function testFixedPlansNeverSendASize(): void
    {
        $body = OrderBuilder::build(['planId' => 'kvm-basic', 'custom' => '2,4,50', 'options' => ['ram' => 8]]);
        $this->assertArrayNotHasKey('custom', $body);
    }

    public function testMissingPlanIsExplained(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Choose a VeloRDP plan');
        OrderBuilder::build(['planId' => '']);
    }

    public function testLongLabelsAreCutTo80Characters(): void
    {
        $body = OrderBuilder::build(['planId' => 'kvm-basic', 'clientLabel' => str_repeat('é', 100)]);
        $this->assertSame(80, mb_strlen($body['clientLabel'], 'UTF-8'));
    }

    public function testCountsAndFlags(): void
    {
        $this->assertSame(0, OrderBuilder::count(-3));
        $this->assertSame(2, OrderBuilder::count('2 addresses'));
        $this->assertSame(0, OrderBuilder::count('none'));
        $this->assertSame(1, OrderBuilder::count(true));
        $this->assertSame(3, OrderBuilder::count(3.9));
        $this->assertTrue(OrderBuilder::flag('on'));
        $this->assertTrue(OrderBuilder::flag('Yes'));
        $this->assertTrue(OrderBuilder::flag(1));
        $this->assertFalse(OrderBuilder::flag('0'));
        $this->assertFalse(OrderBuilder::flag(''));
        $this->assertFalse(OrderBuilder::flag(null));
    }

    public function testNormalizeOptionsHandlesLooseNames(): void
    {
        $this->assertSame(
            ['os' => 'debian-12', 'dedicatedIpv4' => '1', 'extraPortBlocks' => '2'],
            OrderBuilder::normalizeOptions(['os|OS' => 'debian-12|Debian 12', 'IPv4' => '1', 'port_blocks' => ' 2 '])
        );
    }
}
