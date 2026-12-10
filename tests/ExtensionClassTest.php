<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Tests;

use App\Attributes\ExtensionMeta;
use Paymenter\Extensions\Servers\VeloRDP\VeloRDP;
use PHPUnit\Framework\TestCase;

/**
 * Loads the extension class against stand-ins for Paymenter's classes
 * (stubs/paymenter.php, the same signatures as Paymenter's), so a syntax
 * or signature mistake fails here instead of in a Paymenter install.
 */
final class ExtensionClassTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/stubs/paymenter.php';
    }

    public function testMetadataIsReadable(): void
    {
        $attributes = (new \ReflectionClass(VeloRDP::class))->getAttributes(ExtensionMeta::class);
        $this->assertCount(1, $attributes);
        $meta = $attributes[0]->newInstance();
        $this->assertSame('VeloRDP', $meta->name);
        $this->assertSame('1.0.0', $meta->version);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $meta->icon);
        $svg = base64_decode(substr($meta->icon, strlen('data:image/svg+xml;base64,')), true);
        $this->assertIsString($svg);
        $this->assertStringStartsWith('<svg', $svg);
    }

    public function testServerSettings(): void
    {
        $fields = (new VeloRDP([]))->getConfig();
        $names = array_column($fields, 'name');
        $this->assertSame(['api_token', 'webhook_secret', 'label_prefix', 'host'], $names);
        $byName = array_column($fields, null, 'name');
        $this->assertTrue($byName['api_token']['encrypted']);
        $this->assertTrue($byName['webhook_secret']['encrypted']);
        $this->assertTrue($byName['api_token']['required']);
    }

    public function testOneClientAreaTab(): void
    {
        $actions = (new VeloRDP([]))->getActions(new \App\Models\Service());
        $this->assertSame([['type' => 'view', 'name' => 'server', 'label' => 'Server', 'function' => 'serverView']], $actions);
    }

    public function testProductSettingsDefaults(): void
    {
        $this->assertSame(
            ['plan' => 'kvm-basic', 'default_os' => 'ubuntu-24.04', 'billing' => 'term', 'custom_size' => ''],
            VeloRDP::productSettings(['plan' => ' kvm-basic ', 'default_os' => 'ubuntu-24.04'])
        );
        $this->assertSame('hourly', VeloRDP::productSettings(['billing' => 'hourly'])['billing']);
        $this->assertSame('term', VeloRDP::productSettings(['billing' => 'anything else'])['billing']);
    }

    public function testEveryLifecycleHookExists(): void
    {
        foreach (['serverView', 'createServer', 'suspendServer','unsuspendServer', 'terminateServer', 'upgradeServer', 'testConfig', 'getProductConfig', 'getCheckoutConfig', 'webhook', 'clientPower', 'clientReinstall'] as $method) {
            $this->assertTrue(method_exists(VeloRDP::class, $method), $method);
        }
    }
}
