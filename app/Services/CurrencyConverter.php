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

        $rate = $this->rate($from, $to);

        if ($rate !== null) {
            return round($amount * $rate, 2);
        }

        // Ne jamais supposer une parité implicite : cela produirait des
        // montants silencieusement faux (1 EUR = 1 GNF). Mieux vaut refuser
        // l'opération et demander un taux à l'utilisateur/administrateur.
        throw new BusinessException(
            "Taux de change indisponible de {$from} vers {$to}. Renseignez un taux avant d'effectuer cette opération."
        );
    }

    /**
     * Taux brut (non arrondi) pour convertir 1 unité de `$from` en `$to`, ou
     * null s'il n'existe ni taux direct ni taux inverse. Un taux comme
     * GNF → EUR (≈ 0,0001) ne survivrait pas à un arrondi à deux décimales.
     */
    public function rate(string $from, string $to): ?float
    {
        if ($from === $to) {
            return 1.0;
        }

        $direct = ExchangeRate::where('from_currency', $from)
            ->where('to_currency', $to)
            ->latest('fetched_at')
            ->value('rate');

        if ($direct !== null) {
            return (float) $direct;
        }

        $inverse = ExchangeRate::where('from_currency', $to)
            ->where('to_currency', $from)
            ->latest('fetched_at')
            ->value('rate');

        if ($inverse !== null && (float) $inverse > 0) {
            return 1 / (float) $inverse;
        }

        return null;
    }
}
