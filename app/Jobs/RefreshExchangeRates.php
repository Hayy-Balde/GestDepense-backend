<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ExchangeRateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Rafraîchit quotidiennement les taux de change.
 *
 * En cas d'échec, les derniers taux connus restent en place : le convertisseur
 * continue de fonctionner avec eux plutôt que de bloquer les opérations.
 */
class RefreshExchangeRates implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 300;

    public function handle(ExchangeRateService $service): void
    {
        $count = $service->refresh();

        Log::info("Taux de change rafraîchis : {$count} paires.");
    }
}
