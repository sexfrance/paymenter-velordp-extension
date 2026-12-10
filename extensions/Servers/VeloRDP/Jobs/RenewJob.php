<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Jobs;

use App\Models\Invoice;
use App\Models\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\VeloRDP\VeloRDP;

/**
 * A paid invoice for a VeloRDP service: extends the server by the plan's
 * term, from the reseller's balance. Tried three times (after 1 and 10
 * minutes); every try uses the same idempotency key, so it is charged once.
 */
class RenewJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 120;

    /** @var int[] */
    public $backoff = [60, 600];

    public function __construct(public int $serviceId, public int $invoiceId) {}

    public function handle(): void
    {
        $service = Service::find($this->serviceId);
        $invoice = Invoice::find($this->invoiceId);
        if (!$service instanceof Service || $invoice === null) {
            return;
        }
        $outcome = VeloRDP::forService($service)->renewForInvoice($service, $invoice);
        Log::info('[VeloRDP] invoice #' . $this->invoiceId . ', service #' . $this->serviceId . ': ' . $outcome . '.');
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[VeloRDP] invoice #' . $this->invoiceId . ' was paid, but service #' . $this->serviceId . ' could not be extended on VeloRDP: '
            . $e->getMessage() . ' Top up your VeloRDP balance if needed, then extend the server in your VeloRDP dashboard.');
        $service = Service::find($this->serviceId);
        if ($service instanceof Service) {
            VeloRDP::setProp($service, VeloRDP::P_NOTICE, 'Invoice #' . $this->invoiceId . ' was paid, but the server could not be extended on VeloRDP: ' . mb_substr($e->getMessage(), 0, 150));
        }
    }
}
