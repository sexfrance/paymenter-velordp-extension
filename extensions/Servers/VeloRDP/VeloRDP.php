<?php

namespace Paymenter\Extensions\Servers\VeloRDP;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Events\Invoice\Paid as InvoicePaid;
use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Server as ServerModel;
use App\Models\Service;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Servers\VeloRDP\Jobs\ReinstallJob;
use Paymenter\Extensions\Servers\VeloRDP\Jobs\RenewJob;
use Paymenter\Extensions\Servers\VeloRDP\Jobs\SyncJob;
use Paymenter\Extensions\Servers\VeloRDP\Support\ApiClient;
use Paymenter\Extensions\Servers\VeloRDP\Support\ApiException;
use Paymenter\Extensions\Servers\VeloRDP\Support\OrderBuilder;
use Paymenter\Extensions\Servers\VeloRDP\Support\Terms;
use Paymenter\Extensions\Servers\VeloRDP\Support\WebhookVerifier;

/**
 * VeloRDP server extension for Paymenter v1.
 *
 * Sells VeloRDP KVM VPS, LXC containers and Premium VDS from Paymenter. Each
 * server is ordered, renewed and upgraded through the VeloRDP API and paid
 * from the reseller's VeloRDP balance at their reseller discount.
 *
 * What it keeps on each service (as properties, never shown to clients):
 * the VeloRDP order and server ids, when the server was ordered, months
 * still to pay for terms longer than 12 months, the invoices already
 * renewed, and the root password from the last reinstall (encrypted).
 */
#[ExtensionMeta(
    name: 'VeloRDP',
    description: 'Resell VeloRDP KVM VPS, LXC containers and Premium VDS, paid from your VeloRDP balance at your reseller discount.',
    version: '1.0.0',
    author: 'VeloRDP',
    url: 'https://github.com/sexfrance/paymenter-velordp-extension',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA2NCA2NCI+PHJlY3Qgd2lkdGg9IjY0IiBoZWlnaHQ9IjY0IiByeD0iMTQiIGZpbGw9IiMyNTYzZWIiLz48cGF0aCBkPSJNMTYgMTZoOWw3IDIwIDctMjBoOUwzNiA0OGgtOHoiIGZpbGw9IiNmZmYiLz48L3N2Zz4=',
)]
class VeloRDP extends Server
{
    public const NAME = 'VeloRDP';

    public const DASHBOARD = 'https://velordp.cloud/dashboard';

    /** Service property keys. */
    public const P_SERVER = 'velordp_server_id';

    public const P_ORDER = 'velordp_order_id';

    public const P_GENERATION = 'velordp_generation';

    public const P_CREATED = 'velordp_created_at';

    public const P_PENDING = 'velordp_pending_months';

    public const P_RENEWED = 'velordp_renewed_invoices';

    public const P_PASSWORD = 'velordp_root_password';

    public const P_REINSTALL = 'velordp_reinstall_started_at';

    public const P_NOTICE = 'velordp_notice';

    private const PROPERTY_NAMES = [
        self::P_SERVER => 'VeloRDP server ID',
        self::P_ORDER => 'VeloRDP order ID',
        self::P_GENERATION => 'VeloRDP order number for this service',
        self::P_CREATED => 'Ordered on VeloRDP at',
        self::P_PENDING => 'Months still to pay on VeloRDP',
        self::P_RENEWED => 'Invoices renewed on VeloRDP',
        self::P_PASSWORD => 'Root password (encrypted)',
        self::P_REINSTALL => 'Reinstall started at',
        self::P_NOTICE => 'VeloRDP note',
    ];

    /** A reinstall older than this is not shown as running any more. */
    private const REINSTALL_SHOWN_SECONDS = 1800;

    private ?ApiClient $client = null;

    // ---------------------------------------------------------------------
    // Extension setup
    // ---------------------------------------------------------------------

    public function boot(): void
    {
        require __DIR__ . '/routes.php';
        View::addNamespace('velordp', __DIR__ . '/resources/views');
        // Renewals: when an invoice for a VeloRDP service is paid, the server
        // is extended by the plan's term (in a queued job, so the payment is
        // never slowed down or blocked by it).
        Event::listen(InvoicePaid::class, static function ($event): void {
            self::queueRenewals($event->invoice);
        });
    }

    public function getConfig($values = []): array
    {
        return [
            [
                'name' => 'api_token',
                'label' => 'API token',
                'type' => 'text',
                'required' => true,
                'encrypted' => true,
                'description' => 'Starts with velo_. Create it in your VeloRDP dashboard under Reseller; it gets the right scopes there.',
            ],
            [
                'name' => 'webhook_secret',
                'label' => 'Webhook signing secret',
                'type' => 'text',
                'required' => false,
                'encrypted' => true,
                'description' => 'Optional, recommended. In your VeloRDP dashboard (Reseller > Webhooks) add ' . self::webhookUrl() . ', then paste the secret it shows (whsec_...) here.',
            ],
            [
                'name' => 'label_prefix',
                'label' => 'Client label prefix',
                'type' => 'text',
                'required' => false,
                'default' => 'Paymenter',
                'description' => 'Servers are labelled "Paymenter #<service id> <client name>" in your VeloRDP dashboard.',
            ],
            [
                'name' => 'host',
                'label' => 'VeloRDP address',
                'type' => 'text',
                'required' => false,
                'default' => ApiClient::DEFAULT_HOST,
                'description' => 'Leave it as ' . ApiClient::DEFAULT_HOST . '.',
            ],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $reseller = $this->api()->reseller();
            $status = (string) ($reseller['reseller']['status'] ?? '');
            if ($status !== 'approved') {
                return 'The token works, but this VeloRDP account is not an approved reseller' . ($status !== '' ? ' (status: ' . $status . ')' : '')
                    . '. Ordering needs approval: apply in your VeloRDP dashboard under Reseller.';
            }
            $balance = $this->api()->balance();
            if (!empty($balance['balance']['locked'])) {
                return 'Connected, but spending from your VeloRDP balance is paused for a payment check. Orders and renewals are refused until it is lifted; VeloRDP support can tell you more.';
            }
        } catch (ApiException $e) {
            return $e->getMessage() . ($e->getErrorCode() === 'insufficient_scope' ? ' Create a token on the VeloRDP Reseller page; it selects the right scopes.' : '');
        }

        return true;
    }

    public function getProductConfig($values = []): array
    {
        try {
            $catalog = $this->catalog();
        } catch (ApiException $e) {
            return [[
                'name' => 'velordp_error',
                'type' => 'placeholder',
                'label' => 'Could not load the VeloRDP catalogue: ' . $e->getMessage() . ' Check the server settings and use Test connection.',
            ]];
        }

        $images = [];
        foreach ($this->images($catalog) as $image) {
            $images[$image['id']] = $image['label'];
        }

        return [
            [
                'name' => 'plan',
                'label' => 'VeloRDP plan',
                'type' => 'select',
                'required' => true,
                'options' => $this->planOptions($catalog),
                'description' => 'The plan this product sells. Custom builds need the custom size below.',
            ],
            [
                'name' => 'default_os',
                'label' => 'Default operating system',
                'type' => 'select',
                'required' => true,
                'default' => 'ubuntu-24.04',
                'options' => $images,
                'description' => 'Preselected at checkout, where the client can pick another.',
            ],
            [
                'name' => 'billing',
                'label' => 'VeloRDP billing',
                'type' => 'select',
                'required' => true,
                'default' => 'term',
                'options' => [
                    'term' => 'Prepay the same term the client pays (renewed when they pay)',
                    'hourly' => 'Pay as you go (charged hourly from your balance)',
                ],
            ],
            [
                'name' => 'custom_size',
                'label' => 'Custom size',
                'type' => 'text',
                'required' => false,
                'placeholder' => '2,4,50',
                'description' => 'Custom builds only: vCPU,RAM GB,storage GB.',
            ],
        ];
    }

    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        $settings = is_array($settings) ? $settings : [];
        $options = [];
        try {
            $catalog = $this->catalog();
            foreach ($this->images($catalog, $this->productLine((string) ($settings['plan'] ?? ''), $catalog)) as $image) {
                $options[$image['id']] = $image['label'];
            }
        } catch (ApiException $e) {
            Log::warning('[VeloRDP] could not load images for checkout: ' . $e->getMessage());
        }

        $fields = [];
        if ($options) {
            $fields[] = [
                'name' => 'os',
                'label' => 'Operating system',
                'type' => 'select',
                'required' => true,
                'default' => isset($options[$settings['default_os'] ?? '']) ? $settings['default_os'] : array_key_first($options),
                'options' => $options,
            ];
        }
        $fields[] = [
            'name' => 'hostname',
            'label' => 'Hostname (optional)',
            'type' => 'text',
            'required' => false,
            'placeholder' => 'server1.example.com',
            'validation' => ['nullable', 'max:128', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/i'],
            'description' => 'Letters, digits, hyphens and dots. Leave it empty and one is made up.',
        ];

        return $fields;
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    public function createServer(Service $service, $settings, $properties)
    {
        $props = self::props($service);
        if (!empty($props[self::P_SERVER]) || !empty($props[self::P_ORDER])) {
            throw new Exception('This service already has a VeloRDP server or an order being set up. Nothing was ordered; terminate it first to replace it.');
        }
        $s = self::productSettings(is_array($settings) ? $settings : []);
        $properties = is_array($properties) ? $properties : [];
        $generation = max(1, (int) ($props[self::P_GENERATION] ?? 1));
        [$cycle, $rest] = $this->termFor($service, $s['billing']);

        $body = OrderBuilder::build([
            'planId' => $s['plan'],
            'billingCycle' => $cycle,
            'os' => $s['default_os'],
            'hostname' => (string) ($properties['hostname'] ?? ''),
            'custom' => $s['custom_size'],
            'clientLabel' => $this->labelFor($service),
            'options' => $properties,
        ]);

        $key = Terms::idempotencyKey('paymenter', self::fingerprint(), 'svc', $service->id, 'create', $generation);
        $result = $this->api()->createOrder($body, $key);
        $order = isset($result['order']) && is_array($result['order']) ? $result['order'] : [];
        $orderId = (string) ($order['id'] ?? '');
        if ($orderId === '') {
            throw new Exception('VeloRDP accepted the order but sent no order id. Check Orders in your VeloRDP dashboard before you try again.');
        }

        self::setProp($service, self::P_ORDER, $orderId);
        self::setProp($service, self::P_SERVER, self::firstServerId($order));
        self::setProp($service, self::P_CREATED, (string) time());
        self::setProp($service, self::P_PENDING, $rest > 0 ? (string) $rest : null);
        self::setProp($service, self::P_GENERATION, (string) $generation);
        self::setProp($service, self::P_PASSWORD, null);
        self::setProp($service, self::P_NOTICE, null);

        Log::info('[VeloRDP] order ' . $orderId . ' placed for service #' . $service->id . ' (' . $s['plan'] . ', ' . $cycle . '), paid from your balance.');

        // Links the server once it exists and pays the rest of a long term.
        SyncJob::dispatch((int) $service->id, 1)->delay(now()->addMinute());

        return [];
    }

    public function suspendServer(Service $service, $settings, $properties)
    {
        $serverId = $this->serverId($service);
        if ($serverId === null) {
            throw new Exception('The server is still being set up, so there is nothing to stop yet. Suspend again once it is ready.');
        }
        $res = $this->api()->getServer($serverId);
        if (($res['server']['status'] ?? '') === 'active' && ($res['status']['state'] ?? '') !== 'stopped') {
            try {
                $this->api()->power($serverId, 'stop');
            } catch (ApiException $e) {
                if ($e->getStatus() !== 409) {
                    throw $e;
                }
            }
        }
        self::setProp($service, self::P_NOTICE, 'Stopped on ' . date('Y-m-d') . ' because the service was suspended.');

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties)
    {
        $serverId = $this->serverId($service);
        if ($serverId === null) {
            return true;
        }
        $res = $this->api()->getServer($serverId);
        $status = (string) ($res['server']['status'] ?? '');
        if ($status === 'suspended') {
            throw new Exception('The server is suspended on VeloRDP itself (its paid period ended, or your balance ran out for a pay-as-you-go server). Top up or extend it in your VeloRDP dashboard, then unsuspend again.');
        }
        if ($status === 'active' && ($res['status']['state'] ?? '') !== 'running') {
            try {
                $this->api()->power($serverId, 'start');
            } catch (ApiException $e) {
                if ($e->getStatus() !== 409) {
                    throw $e;
                }
            }
        }
        self::setProp($service, self::P_NOTICE, null);

        return true;
    }

    public function terminateServer(Service $service, $settings, $properties)
    {
        $props = self::props($service);
        $serverId = $this->serverId($service);
        if ($serverId === null && !empty($props[self::P_ORDER])) {
            throw new Exception('The server of VeloRDP order ' . $props[self::P_ORDER] . ' is still being set up. Terminate again in a few minutes.');
        }
        if ($serverId !== null) {
            try {
                $this->api()->deleteServer($serverId);
            } catch (ApiException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }
            }
        }
        foreach ([self::P_SERVER, self::P_ORDER, self::P_CREATED, self::P_PENDING, self::P_RENEWED, self::P_PASSWORD, self::P_REINSTALL, self::P_NOTICE] as $key) {
            self::setProp($service, $key, null);
        }
        self::setProp($service, self::P_GENERATION, (string) (max(1, (int) ($props[self::P_GENERATION] ?? 1)) + 1));
        Log::info('[VeloRDP] server ' . ($serverId ?? '-') . ' of service #' . $service->id . ' deleted.');

        return true;
    }

    public function upgradeServer(Service $service, $settings, $properties)
    {
        $s = self::productSettings(is_array($settings) ? $settings : []);
        $serverId = $this->serverId($service);
        if ($serverId === null) {
            throw new Exception('The server is still being set up. Upgrade again once it is ready.');
        }
        $res = $this->api()->getServer($serverId);
        $server = isset($res['server']) && is_array($res['server']) ? $res['server'] : [];
        $current = (string) ($server['plan']['id'] ?? '');
        $generation = max(1, (int) (self::props($service)[self::P_GENERATION] ?? 1));

        if (OrderBuilder::isCustomPlan($s['plan'])) {
            $size = OrderBuilder::size($s['custom_size'], OrderBuilder::normalizeOptions(is_array($properties) ? $properties : []));
            if ($size === null) {
                throw new Exception('Set the custom size (vCPU, RAM GB, storage GB) in the product\'s server settings first.');
            }
            $now = isset($server['resources']) && is_array($server['resources']) ? $server['resources'] : [];
            if ((int) ($now['vcpu'] ?? 0) === $size['vcpu'] && (int) ($now['ramGb'] ?? 0) === $size['ramGb'] && (int) ($now['storageGb'] ?? 0) === $size['storageGb']) {
                return true;
            }
            $choice = ['size' => $size];
            $tag = $size['vcpu'] . 'c' . $size['ramGb'] . 'g' . $size['storageGb'] . 'd';
        } else {
            if ($s['plan'] === '' || $s['plan'] === $current) {
                throw new Exception('Nothing to upgrade on VeloRDP: the server is already on ' . ($current !== '' ? $current : 'this plan')
                    . '. Add-on changes (extra IPv4, ports, storage) cannot be made through the API yet: open a ticket with VeloRDP support and they add them by hand.');
            }
            $choice = ['planId' => $s['plan']];
            $tag = $s['plan'];
        }

        try {
            $this->api()->upgrade($serverId, $choice, Terms::idempotencyKey('paymenter', self::fingerprint(), 'svc', $service->id, 'upgrade', $tag, $generation));
        } catch (ApiException $e) {
            if (in_array($e->getErrorCode(), ['invalid_upgrade', 'not_upgradable'], true)) {
                throw new Exception($e->getMessage() . ' VeloRDP servers move up within their line (for example KVM Basic to KVM Plus); a downgrade or a change of line needs a new server.', 0, $e);
            }
            throw $e;
        }
        Log::info('[VeloRDP] server ' . $serverId . ' of service #' . $service->id . ' upgraded to ' . $tag . ', paid from your balance.');

        return true;
    }

    // ---------------------------------------------------------------------
    // Client area
    // ---------------------------------------------------------------------

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        return [
            ['type' => 'view', 'name' => 'server', 'label' => 'Server', 'function' => 'serverView'],
        ];
    }

    public function serverView(Service $service, $settings, $properties, $view)
    {
        $data = [
            'service' => $service,
            'notice' => session('velordp_notice'),
            'error' => null,
            'server' => null,
            'live' => null,
            'stateLabel' => 'Unknown',
            'liveState' => '',
            'images' => [],
            'password' => null,
            'canManage' => false,
            'setupPending' => false,
            'reinstallRunning' => false,
        ];
        try {
            $synced = $this->syncService($service);
            $server = $synced['server'];
            $props = $synced['props'];
            $data['server'] = $server;
            if ($server === null) {
                $data['setupPending'] = !empty($props[self::P_ORDER]);
                $data['stateLabel'] = $data['setupPending'] ? 'Being set up' : 'Not set up yet';
            } else {
                $status = (string) ($server['status'] ?? '');
                $live = is_array($synced['live']) ? (string) ($synced['live']['state'] ?? '') : '';
                $data['liveState'] = $status === 'active' ? $live : $status;
                $data['stateLabel'] = self::stateLabel($status, $live);
                $data['setupPending'] = in_array($status, ['pending', 'provisioning'], true);
                $data['canManage'] = $status === 'active' && $service->status === Service::STATUS_ACTIVE;
                if ($data['canManage']) {
                    $data['images'] = $this->images($this->catalog(), (string) ($server['product'] ?? ''));
                }
            }
            if (!empty($props[self::P_PASSWORD])) {
                try {
                    $data['password'] = Crypt::decryptString($props[self::P_PASSWORD]);
                } catch (\Throwable $e) {
                    $data['password'] = null;
                }
            }
            $started = (int) ($props[self::P_REINSTALL] ?? 0);
            $data['reinstallRunning'] = $started > 0 && time() - $started < self::REINSTALL_SHOWN_SECONDS;
        } catch (\Throwable $e) {
            Log::warning('[VeloRDP] client view of service #' . $service->id . ': ' . $e->getMessage());
            $data['error'] = 'Live details are not available right now. Your server is not affected; please try again in a minute.';
        }

        return view('velordp::server', $data);
    }

    /** POST /extensions/velordp/services/{service}/power */
    public function clientPower(Request $request, Service $service)
    {
        $guard = self::guardClient($request, $service);
        if ($guard !== null) {
            return $guard;
        }
        $action = (string) $request->input('action');
        if (!in_array($action, ['start', 'stop', 'reboot'], true)) {
            return self::back($service, false, 'Choose Start, Stop or Restart.');
        }
        $ext = self::forService($service);
        $serverId = $ext->serverId($service);
        if ($serverId === null) {
            return self::back($service, false, 'Your server is still being set up. This usually takes a few minutes.');
        }
        try {
            $ext->api()->power($serverId, $action);
        } catch (ApiException $e) {
            return self::back($service, false, self::clientMessage($e));
        }
        $done = ['start' => 'The server is starting. It is reachable in about a minute.', 'stop' => 'The server is stopping. Your files are kept.', 'reboot' => 'The server is restarting. It is back in about a minute.'];

        return self::back($service, true, $done[$action]);
    }

    /** POST /extensions/velordp/services/{service}/reinstall */
    public function clientReinstall(Request $request, Service $service)
    {
        $guard = self::guardClient($request, $service);
        if ($guard !== null) {
            return $guard;
        }
        if (!$request->boolean('confirm')) {
            return self::back($service, false, 'Tick the box to confirm that everything on the server may be erased.');
        }
        $os = trim((string) $request->input('os'));
        $ext = self::forService($service);
        $serverId = $ext->serverId($service);
        if ($serverId === null) {
            return self::back($service, false, 'Your server is still being set up. This usually takes a few minutes.');
        }
        try {
            $res = $ext->api()->getServer($serverId);
            $allowed = array_column($ext->images($ext->catalog(), (string) ($res['server']['product'] ?? '')), 'id');
        } catch (ApiException $e) {
            return self::back($service, false, self::clientMessage($e));
        }
        if ($os === '' || !in_array($os, $allowed, true)) {
            return self::back($service, false, 'Choose an operating system from the list.');
        }
        $started = (int) (self::props($service)[self::P_REINSTALL] ?? 0);
        if ($started > 0 && time() - $started < self::REINSTALL_SHOWN_SECONDS) {
            return self::back($service, false, 'A reinstall is already running. It takes a few minutes; the new password shows here when it is done.');
        }

        self::setProp($service, self::P_REINSTALL, (string) time());
        ReinstallJob::dispatch((int) $service->id, $os);

        return self::back($service, true, 'The reinstall has started. It takes a few minutes; you can leave this page. The new root password shows here when it is done.');
    }

    /** Called by ReinstallJob. */
    public function runReinstall(Service $service, string $os): void
    {
        $serverId = $this->serverId($service);
        try {
            if ($serverId === null) {
                throw new ApiException('Your server is still being set up.', 409, 'not_ready');
            }
            $result = $this->api()->reinstall($serverId, $os);
            $password = (string) ($result['credentials']['password'] ?? '');
            if ($password !== '') {
                self::setProp($service, self::P_PASSWORD, Crypt::encryptString($password));
            }
            self::setProp($service, self::P_NOTICE, 'Reinstalled with ' . $os . ' on ' . date('Y-m-d H:i') . '.');
        } catch (ApiException $e) {
            self::setProp($service, self::P_NOTICE, 'The last reinstall did not finish: ' . self::clientMessage($e));
            Log::warning('[VeloRDP] reinstall of service #' . $service->id . ' failed: ' . $e->getMessage());
        } finally {
            self::setProp($service, self::P_REINSTALL, null);
        }
    }

    // ---------------------------------------------------------------------
    // Webhook
    // ---------------------------------------------------------------------

    /** POST /extensions/velordp/webhook */
    public function webhook(Request $request)
    {
        $body = (string) $request->getContent();
        $secrets = [];
        foreach (ServerModel::where('extension', self::NAME)->get() as $server) {
            $config = ExtensionHelper::settingsToArray($server->settings);
            if (!empty($config['webhook_secret'])) {
                $secrets[] = (string) $config['webhook_secret'];
            }
        }
        if (!$secrets) {
            return response()->json(['error' => 'No webhook secret is set up yet. Paste it into the VeloRDP server settings in Paymenter.'], 503);
        }
        if (!WebhookVerifier::verifyAny($secrets, (string) $request->header('X-VeloRDP-Signature'), (string) $request->header('X-VeloRDP-Timestamp'), $body)) {
            return response()->json(['error' => 'The signature does not match, or the delivery is more than five minutes old.'], 401);
        }
        $event = WebhookVerifier::parse($body);
        if ($event === null) {
            return response()->json(['error' => 'The body is not a VeloRDP event.'], 400);
        }
        $seenKey = 'velordp:event:' . sha1($event['id']);
        if (!Cache::add($seenKey, 1, now()->addDays(14))) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }
        try {
            $this->handleEvent($event['type'], $event['data']);
        } catch (\Throwable $e) {
            Cache::forget($seenKey);
            Log::error('[VeloRDP] webhook ' . $event['type'] . ' not handled: ' . $e->getMessage());

            return response()->json(['error' => 'Not handled this time; please send it again.'], 500);
        }

        return response()->json(['ok' => true]);
    }

    /** @param array<string, mixed> $data */
    private function handleEvent(string $type, array $data): void
    {
        if ($type === 'test') {
            Log::info('[VeloRDP] test webhook received. Deliveries reach Paymenter.');

            return;
        }
        if ($type === 'balance.low') {
            Log::warning(sprintf(
                '[VeloRDP] Your VeloRDP balance is EUR %.2f, below EUR %.2f. Orders, renewals and upgrades are paid from it: top up at %s/billing?topup=1. Nothing has been suspended.',
                (float) ($data['balance'] ?? 0),
                (float) ($data['threshold'] ?? 0),
                self::DASHBOARD
            ));

            return;
        }
        if ($type === 'invoice.paid') {
            Log::info(sprintf('[VeloRDP] payment %s: EUR %.2f (%s).', (string) ($data['invoiceId'] ?? ''), (float) ($data['amount'] ?? 0), (string) ($data['description'] ?? '')));

            return;
        }
        if (!str_starts_with($type, 'server.') || empty($data['serviceId'])) {
            return;
        }

        $serverId = (string) $data['serviceId'];
        $service = self::findService($serverId, isset($data['clientLabel']) && is_string($data['clientLabel']) ? $data['clientLabel'] : null);
        if ($service === null) {
            return;
        }

        if ($type === 'server.deleted') {
            if (in_array($service->status, [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED], true)) {
                self::setProp($service, self::P_NOTICE, 'Deleted on VeloRDP on ' . date('Y-m-d H:i') . ' while the service was still ' . $service->status . '.');
                Log::warning('[VeloRDP] server ' . $serverId . ' was deleted outside Paymenter, but service #' . $service->id . ' is still ' . $service->status . '. A server deleted in the VeloRDP dashboard can be restored there for a short while.');
            }

            return;
        }

        self::forService($service)->syncService($service);

        if ($type === 'server.suspended') {
            $reasons = [
                'expired' => 'its paid period on VeloRDP ended (extend it in your VeloRDP dashboard, or it renews when the client pays)',
                'balance' => 'your VeloRDP balance ran out (pay as you go)',
                'other' => 'the VeloRDP team paused it (VeloRDP support can tell you why)',
            ];
            $why = $reasons[(string) ($data['reason'] ?? 'other')] ?? $reasons['other'];
            self::setProp($service, self::P_NOTICE, 'Suspended on VeloRDP on ' . date('Y-m-d H:i') . ': ' . $why . '.');
            Log::warning('[VeloRDP] server ' . $serverId . ' of service #' . $service->id . ' was suspended because ' . $why . '. Its files are kept.');
        } else {
            Log::info('[VeloRDP] ' . $type . ' for server ' . $serverId . ' (service #' . $service->id . ').');
        }
    }

    /** The service a VeloRDP server belongs to, by its stored id or, for a new server, by its label. */
    private static function findService(string $serverId, ?string $label): ?Service
    {
        $service = Service::whereHas('properties', function ($q) use ($serverId) {
            $q->where('key', self::P_SERVER)->where('value', $serverId);
        })->first();
        if ($service instanceof Service) {
            return $service;
        }
        if ($label === null || !preg_match('/^(.{1,40}?) #(\d{1,10})(?:\s|$)/', $label, $m)) {
            return null;
        }
        $candidate = Service::find((int) $m[2]);
        if (!$candidate instanceof Service) {
            return null;
        }
        $props = self::props($candidate);
        if (empty($props[self::P_ORDER]) || !empty($props[self::P_SERVER])) {
            return null;
        }
        try {
            $found = self::forService($candidate)->serverId($candidate);
        } catch (\Throwable $e) {
            return null;
        }

        return $found === $serverId ? $candidate : null;
    }

    // ---------------------------------------------------------------------
    // Renewals
    // ---------------------------------------------------------------------

    /** @param mixed $invoice an App\Models\Invoice */
    public static function queueRenewals($invoice): void
    {
        try {
            foreach ($invoice->items as $item) {
                if ($item->reference_type !== Service::class) {
                    continue;
                }
                $service = $item->reference;
                if (!$service instanceof Service) {
                    continue;
                }
                $server = $service->product?->server;
                if (!$server || $server->extension !== self::NAME) {
                    continue;
                }
                RenewJob::dispatch((int) $service->id, (int) $invoice->id);
            }
        } catch (\Throwable $e) {
            Log::error('[VeloRDP] could not queue the renewals of invoice #' . ($invoice->id ?? '?') . ': ' . $e->getMessage());
        }
    }

    /**
     * Extends the server for a paid renewal invoice. Called by RenewJob.
     *
     * @param mixed $invoice an App\Models\Invoice
     * @return string what happened, for the log
     */
    public function renewForInvoice(Service $service, $invoice): string
    {
        $props = self::props($service);
        $created = (int) ($props[self::P_CREATED] ?? 0);
        if ($created === 0) {
            return 'skipped: not ordered on VeloRDP yet (the first invoice orders the whole term)';
        }
        $invoiceTime = $invoice->created_at ? strtotime((string) $invoice->created_at) : 0;
        if ($invoiceTime !== false && $invoiceTime > 0 && $invoiceTime <= $created) {
            return 'skipped: the invoice that paid for the order';
        }
        $done = array_values(array_filter(explode(',', (string) ($props[self::P_RENEWED] ?? ''))));
        if (in_array((string) $invoice->id, $done, true)) {
            return 'skipped: already renewed for this invoice';
        }
        $s = self::productSettings(ExtensionHelper::settingsToArray($service->product->settings));
        if ($s['billing'] === 'hourly') {
            return 'skipped: pay as you go';
        }
        $months = $this->planMonths($service);
        if ($months === null) {
            return 'skipped: the plan has no whole-month term';
        }
        $serverId = $this->serverId($service);
        if ($serverId === null) {
            throw new Exception('The server of service #' . $service->id . ' is still being set up; the renewal is tried again.');
        }
        $generation = max(1, (int) ($props[self::P_GENERATION] ?? 1));
        foreach (Terms::split($months) as $i => $part) {
            $this->api()->extend($serverId, $part, Terms::idempotencyKey('paymenter', self::fingerprint(), 'svc', $service->id, 'renew', 'inv', $invoice->id, $generation, $i));
        }
        $done[] = (string) $invoice->id;
        self::setProp($service, self::P_RENEWED, implode(',', array_slice($done, -20)));

        return 'extended by ' . $months . ' month' . ($months === 1 ? '' : 's') . ', paid from your balance';
    }

    // ---------------------------------------------------------------------
    // Sync
    // ---------------------------------------------------------------------

    /**
     * Brings a service up to date with VeloRDP: links the server, pays the
     * rest of a long term once it is active, sets its client label.
     *
     * @return array{server: array<string, mixed>|null, live: array<string, mixed>|null, props: array<string, string>}
     */
    public function syncService(Service $service): array
    {
        $serverId = $this->serverId($service);
        if ($serverId === null) {
            return ['server' => null, 'live' => null, 'props' => self::props($service)];
        }
        try {
            $res = $this->api()->getServer($serverId);
        } catch (ApiException $e) {
            if ($e->isNotFound()) {
                self::setProp($service, self::P_NOTICE, 'VeloRDP server ' . $serverId . ' no longer exists.');

                return ['server' => null, 'live' => null, 'props' => self::props($service)];
            }
            throw $e;
        }
        $server = isset($res['server']) && is_array($res['server']) ? $res['server'] : [];
        $live = isset($res['status']) && is_array($res['status']) ? $res['status'] : null;
        $props = self::props($service);

        $pending = (int) ($props[self::P_PENDING] ?? 0);
        if ($pending > 0 && ($server['status'] ?? '') === 'active') {
            $generation = max(1, (int) ($props[self::P_GENERATION] ?? 1));
            try {
                foreach (Terms::split($pending) as $i => $part) {
                    $this->api()->extend($serverId, $part, Terms::idempotencyKey('paymenter', self::fingerprint(), 'svc', $service->id, 'create-rest', $generation, $i));
                }
                self::setProp($service, self::P_PENDING, null);
                Log::info('[VeloRDP] server ' . $serverId . ' of service #' . $service->id . ' extended by ' . $pending . ' more months to match the client\'s term.');
            } catch (ApiException $e) {
                self::setProp($service, self::P_NOTICE, Terms::cut('The remaining ' . $pending . ' months could not be paid yet: ' . $e->getMessage(), 255));
                Log::warning('[VeloRDP] service #' . $service->id . ': the remaining ' . $pending . ' months could not be paid yet: ' . $e->getMessage() . ' It is tried again with the same request, so nothing is charged twice.');
            }
        }

        if (array_key_exists('clientLabel', $server) && $server['clientLabel'] === null) {
            try {
                $this->api()->setClientLabel($serverId, $this->labelFor($service));
            } catch (ApiException $e) {
                // A label is a convenience; never fail a sync on it.
            }
        }

        return ['server' => $server, 'live' => $live, 'props' => self::props($service)];
    }

    /** The server id, finding it from the order if needed. */
    public function serverId(Service $service): ?string
    {
        $props = self::props($service);
        if (!empty($props[self::P_SERVER])) {
            return $props[self::P_SERVER];
        }
        if (empty($props[self::P_ORDER])) {
            return null;
        }
        $res = $this->api()->getOrder($props[self::P_ORDER]);
        $serverId = self::firstServerId(isset($res['order']) && is_array($res['order']) ? $res['order'] : []);
        if ($serverId !== null) {
            self::setProp($service, self::P_SERVER, $serverId);
        }

        return $serverId;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    public function api(): ApiClient
    {
        if ($this->client === null) {
            $this->client = new ApiClient(
                (string) $this->config('api_token'),
                (string) ($this->config('host') ?? ''),
                null,
                static function (string $action, $request, string $response): void {
                    Log::debug('[VeloRDP] ' . $action, ['request' => $request, 'response' => mb_substr($response, 0, 2000)]);
                }
            );
        }

        return $this->client;
    }

    /** The extension set up with the settings of the VeloRDP server this service's product uses. */
    public static function forService(Service $service): self
    {
        $server = $service->product?->server;
        if (!$server || $server->extension !== self::NAME) {
            throw new Exception('Service #' . $service->id . ' is not sold through the VeloRDP extension.');
        }

        return new self(ExtensionHelper::settingsToArray($server->settings));
    }

    /** @return array<string, string> */
    public static function props(Service $service): array
    {
        $out = [];
        foreach ($service->properties()->get(['key', 'value']) as $property) {
            $out[(string) $property->key] = (string) $property->value;
        }

        return $out;
    }

    public static function setProp(Service $service, string $key, ?string $value): void
    {
        if ($value === null || $value === '') {
            $service->properties()->where('key', $key)->delete();

            return;
        }
        $service->properties()->updateOrCreate(['key' => $key], ['name' => self::PROPERTY_NAMES[$key] ?? $key, 'value' => $value]);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{plan: string, default_os: string, billing: string, custom_size: string}
     */
    public static function productSettings(array $settings): array
    {
        return [
            'plan' => trim((string) ($settings['plan'] ?? '')),
            'default_os' => trim((string) ($settings['default_os'] ?? '')),
            'billing' => ($settings['billing'] ?? '') === 'hourly' ? 'hourly' : 'term',
            'custom_size' => trim((string) ($settings['custom_size'] ?? '')),
        ];
    }

    /** Months in the service's plan, or null when it has no whole-month term. */
    private function planMonths(Service $service): ?int
    {
        $plan = $service->plan;
        if (!$plan || in_array((string) $plan->type, ['free', 'one-time'], true)) {
            return null;
        }

        return Terms::monthsForUnit((string) $plan->billing_unit, (int) $plan->billing_period);
    }

    /** @return array{0: string, 1: int} VeloRDP billingCycle and the months left to extend */
    private function termFor(Service $service, string $billing): array
    {
        if ($billing === 'hourly') {
            return ['hourly', 0];
        }
        $months = $this->planMonths($service);
        if ($months === null) {
            throw new Exception('This plan does not bill in whole months or years, so VeloRDP cannot match its term. Use a monthly or yearly plan, or set "VeloRDP billing" to "Pay as you go".');
        }
        $parts = Terms::split($months);
        $first = (int) array_shift($parts);

        return [Terms::cycleIdForMonths($first), (int) array_sum($parts)];
    }

    private function labelFor(Service $service): string
    {
        $user = $service->user;
        $who = $user ? trim(((string) ($user->first_name ?? '')) . ' ' . ((string) ($user->last_name ?? ''))) : '';

        return Terms::clientLabel((string) ($this->config('label_prefix') ?: 'Paymenter'), (int) $service->id, $who);
    }

    private static function fingerprint(): string
    {
        return Terms::fingerprint((string) config('app.url'));
    }

    private static function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . '/extensions/velordp/webhook';
    }

    /** @param array<string, mixed> $order */
    private static function firstServerId(array $order): ?string
    {
        foreach (isset($order['servers']) && is_array($order['servers']) ? $order['servers'] : [] as $server) {
            if (is_array($server) && !empty($server['id']) && ($server['status'] ?? '') !== 'terminated') {
                return (string) $server['id'];
            }
        }

        return null;
    }

    /** @return array<string, mixed> the catalogue, cached for an hour */
    public function catalog(): array
    {
        $key = 'velordp:catalog:' . substr(sha1($this->api()->getBaseUrl()), 0, 12);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $catalog = $this->api()->catalog();
        Cache::put($key, $catalog, now()->addHour());

        return $catalog;
    }

    /**
     * @param array<string, mixed> $catalog
     * @return array<string, string>
     */
    private function planOptions(array $catalog): array
    {
        $lines = ['kvm' => 'KVM VPS', 'lxc' => 'LXC container', 'vds' => 'Premium VDS', 'openclaw' => 'OpenClaw VPS', 'ipfwd' => 'IP Forwarding'];
        $out = [];
        foreach (isset($catalog['plans']) && is_array($catalog['plans']) ? $catalog['plans'] : [] as $plan) {
            if (!is_array($plan) || empty($plan['id']) || ($plan['category'] ?? '') === 'ipfwd') {
                continue;
            }
            $specs = isset($plan['specs']) && is_array($plan['specs']) ? $plan['specs'] : [];
            $bits = [];
            if (!empty($specs['vcpu']) || !empty($specs['cores'])) {
                $bits[] = ($specs['vcpu'] ?? $specs['cores']) . ' vCPU';
            }
            if (!empty($specs['ram'])) {
                $bits[] = $specs['ram'] . ' RAM';
            }
            if (!empty($specs['storage'])) {
                $bits[] = $specs['storage'];
            }
            $line = $lines[(string) ($plan['category'] ?? '')] ?? (string) ($plan['category'] ?? '');
            $price = isset($plan['price']) ? ' - EUR ' . number_format((float) $plan['price'], 2) . '/month list' : '';
            $out[(string) $plan['id']] = trim($line . ' ' . ($plan['name'] ?? '')) . ($bits ? ' (' . implode(', ', $bits) . ')' : '') . $price;
        }
        $out['kvm-custom'] = 'KVM VPS custom build (set "Custom size")';
        $out['lxc-custom'] = 'LXC container custom build (set "Custom size")';
        $out['vds-custom'] = 'Premium VDS custom build (set "Custom size")';

        return $out;
    }

    /**
     * @param array<string, mixed> $catalog
     * @return array<int, array{id: string, label: string}>
     */
    private function images(array $catalog, string $line = ''): array
    {
        $out = [];
        foreach (isset($catalog['images']) && is_array($catalog['images']) ? $catalog['images'] : [] as $image) {
            if (!is_array($image) || empty($image['id'])) {
                continue;
            }
            $kinds = isset($image['kinds']) && is_array($image['kinds']) ? $image['kinds'] : [];
            if ($line !== '' && !in_array($line, $kinds, true)) {
                continue;
            }
            $out[] = ['id' => (string) $image['id'], 'label' => (string) ($image['label'] ?? $image['id'])];
        }

        return $out;
    }

    /**
     * The product line of a plan id ("kvm-basic" is kvm), for the OS list.
     *
     * @param array<string, mixed> $catalog
     */
    private function productLine(string $planId, array $catalog): string
    {
        foreach (isset($catalog['plans']) && is_array($catalog['plans']) ? $catalog['plans'] : [] as $plan) {
            if (is_array($plan) && ($plan['id'] ?? null) === $planId) {
                return (string) ($plan['category'] ?? '');
            }
        }
        $prefix = strstr($planId, '-', true);

        return $prefix === false ? '' : $prefix;
    }

    private static function stateLabel(string $status, string $live): string
    {
        if ($status === 'active') {
            return $live === 'running' ? 'Running' : ($live === 'stopped' ? 'Stopped' : 'Active');
        }
        $labels = ['pending' => 'Being set up', 'provisioning' => 'Being set up', 'suspended' => 'Suspended', 'deleted' => 'Deleted', 'terminated' => 'Removed'];

        return $labels[$status] ?? ($status === '' ? 'Unknown' : ucfirst($status));
    }

    /**
     * What a client sees when a power or reinstall call fails. Never passes
     * on anything about the reseller's balance or prices.
     */
    private static function clientMessage(ApiException $e): string
    {
        return match ($e->getErrorCode()) {
            'conflict', 'not_ready', 'invalid_os' => $e->getMessage(),
            'rate_limited' => 'Too many requests in a short time. Please wait a minute and try again.',
            default => 'The action could not be completed right now. Please try again in a few minutes, or contact support and we will help.',
        };
    }

    /** Only the service's owner (or someone allowed to view it), only while it is active. */
    private static function guardClient(Request $request, Service $service)
    {
        $user = $request->user();
        if (!$user || ((int) $service->user_id !== (int) $user->id && $user->cannot('view', $service))) {
            abort(404);
        }
        $server = $service->product?->server;
        if (!$server || $server->extension !== self::NAME) {
            abort(404);
        }
        if ($service->status !== Service::STATUS_ACTIVE) {
            return self::back($service, false, 'This service is not active, so its server cannot be controlled here.');
        }

        return null;
    }

    private static function back(Service $service, bool $ok, string $text)
    {
        return redirect()->route('services.show', $service)->with('velordp_notice', ['ok' => $ok, 'text' => $text]);
    }
}
