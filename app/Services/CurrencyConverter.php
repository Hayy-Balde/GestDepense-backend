<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\ExchangeRate;

class CurrencyConverter
{
    public function convert(float $amount, string $from, string $to): float
    {
        if ($from === $to) {
            return round($amount, 2);
        }

        $rate = ExchangeRate::where('from_currency', $from)
            ->where('to_currency', $to)
            ->latest('fetched_at')
            ->value('rate');

        if ($rate !== null) {
            return round($amount * (float) $rate, 2);
        }

        // Try the inverse rate (1 / rate)
        $inverse = ExchangeRate::where('from_currency', $to)
            ->where('to_currency', $from)
            ->latest('fetched_at')
            ->value('rate');

        if ($inverse !== null && (float) $inverse > 0) {
            return round($amount / (float) $inverse, 2);
        }

        // Ne jamais supposer une parité implicite : cela produirait des
        // montants silencieusement faux (1 EUR = 1 GNF). Mieux vaut refuser
        // l'opération et demander un taux à l'utilisateur/administrateur.
        throw new BusinessException(
            "Taux de change indisponible de {$from} vers {$to}. Renseignez un taux avant d'effectuer cette opération."
        );
    }
}
