<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Jobs;

use App\Models\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\VeloRDP\VeloRDP;

/**
 * After an order: links the new server to its service once VeloRDP has made
 * it, and pays the rest of a term longer than 12 months once it is active.
 * Runs again every two minutes until both are done, for at most an hour.
 * The webhook does the same work sooner when it is set up.
 */
class SyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const MAX_ATTEMPTS = 30;

    public $tries = 1;

    public $timeout = 120;

    public function __construct(public int $serviceId, public int $attempt = 1) {}

    public function handle(): void
    {
        $service = Service::find($this->serviceId);
        if (!$service instanceof Service) {
            return;
        }
        try {
            $result = VeloRDP::forService($service)->syncService($service);
            $done = ($result['server']['status'] ?? null) === 'active' && empty($result['props'][VeloRDP::P_PENDING]);
        } catch (\Throwable $e) {
            Log::warning('[VeloRDP] sync of service #' . $this->serviceId . ' failed: ' . $e->getMessage());
            $done = false;
        }
        if (!$done && $this->attempt < self::MAX_ATTEMPTS) {
            self::dispatch($this->serviceId, $this->attempt + 1)->delay(now()->addMinutes(2));
        }
    }
}
