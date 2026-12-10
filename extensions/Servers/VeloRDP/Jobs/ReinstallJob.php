<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Jobs;

use App\Models\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Paymenter\Extensions\Servers\VeloRDP\Support\ApiClient;
use Paymenter\Extensions\Servers\VeloRDP\VeloRDP;

/**
 * A reinstall the client asked for. The VeloRDP API waits for the rebuild
 * (several minutes), so it runs here instead of in the web request; the new
 * root password is stored encrypted on the service and shown to the client.
 */
class ReinstallJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;

    public $timeout = ApiClient::REINSTALL_TIMEOUT + 60;

    public function __construct(public int $serviceId, public string $os) {}

    public function handle(): void
    {
        $service = Service::find($this->serviceId);
        if (!$service instanceof Service) {
            return;
        }
        VeloRDP::forService($service)->runReinstall($service, $this->os);
    }

    public function failed(\Throwable $e): void
    {
        $service = Service::find($this->serviceId);
        if ($service instanceof Service) {
            VeloRDP::setProp($service, VeloRDP::P_REINSTALL, null);
            VeloRDP::setProp($service, VeloRDP::P_NOTICE, 'The last reinstall did not finish. Please try again in a few minutes, or contact support and we will help.');
        }
    }
}
