<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ExchangeRateService;
use Illuminate\Console\Command;
use Throwable;

class RefreshExchangeRatesCommand extends Command
{
    protected $signature = 'exchange-rates:refresh';

    protected $description = 'Récupère les taux de change du jour et met à jour toutes les paires de devises';

    public function handle(ExchangeRateService $service): int
    {
        try {
            $count = $service->refresh();
        } catch (Throwable $e) {
            $this->error('Échec du rafraîchissement : '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$count} paires de taux enregistrées.");

        return self::SUCCESS;
    }
}
