<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\ExchangeRateService;
use Illuminate\Database\Seeder;

/**
 * Taux de référence indicatifs (pivot EUR), utilisés uniquement pour les
 * paires encore absentes : une installation neuve peut ainsi convertir dès le
 * premier jour. Le job `RefreshExchangeRates` (ou la commande
 * `php artisan exchange-rates:refresh`) les remplace par les taux du marché.
 *
 * XOF est arrimé à l'euro (1 EUR = 655,957 XOF) ; les autres valeurs sont
 * approximatives.
 */
class ExchangeRateSeeder extends Seeder
{
    public const REFERENCE_RATES = [
        'EUR' => 1.0,
        'USD' => 1.08,
        'GBP' => 0.85,
        'XOF' => 655.957,
        'GNF' => 9300.0,
    ];

    public function run(ExchangeRateService $service): void
    {
        $service->storeFromBase('EUR', self::REFERENCE_RATES, onlyMissing: true);
    }
}
