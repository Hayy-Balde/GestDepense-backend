<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Stockage et rafraîchissement des taux de change.
 *
 * `CurrencyConverter` refuse toute conversion sans taux (pas de parité
 * implicite). Ce service garantit qu'un taux existe pour chaque paire de
 * devises connues : il récupère les taux d'une devise pivot auprès du
 * fournisseur configuré, puis en déduit toutes les paires croisées.
 */
class ExchangeRateService
{
    /**
     * Récupère les taux auprès du fournisseur et les enregistre.
     *
     * @return int nombre de paires enregistrées
     */
    public function refresh(): int
    {
        $base = strtoupper((string) config('services.exchange_rates.base', 'EUR'));
        $url = rtrim((string) config('services.exchange_rates.url'), '/').'/'.$base;

        $response = Http::timeout(15)->retry(2, 500)->acceptJson()->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("Fournisseur de taux indisponible (HTTP {$response->status()}).");
        }

        $rates = $response->json('rates');

        if (! is_array($rates) || $rates === []) {
            throw new RuntimeException('Réponse du fournisseur de taux invalide : aucun taux.');
        }

        return $this->storeFromBase($base, $rates);
    }

    /**
     * Enregistre toutes les paires entre devises connues à partir des taux
     * d'une devise pivot (1 $base = $rates[X] X).
     *
     * @param  array<string, float|int|string>  $rates
     * @param  bool  $onlyMissing  n'écrit que les paires absentes (seed)
     * @return int nombre de paires enregistrées
     */
    public function storeFromBase(string $base, array $rates, bool $onlyMissing = false): int
    {
        $rates = array_change_key_case($rates, CASE_UPPER);
        $rates[$base] = 1.0;

        $codes = Currency::query()->pluck('code')
            ->map(fn (string $code): string => strtoupper($code))
            ->filter(fn (string $code): bool => isset($rates[$code]) && (float) $rates[$code] > 0)
            ->values()
            ->all();

        $now = Carbon::now();
        $stored = 0;

        DB::transaction(function () use ($codes, $rates, $now, $onlyMissing, &$stored): void {
            foreach ($codes as $from) {
                foreach ($codes as $to) {
                    if ($from === $to) {
                        continue;
                    }

                    $pair = ['from_currency' => $from, 'to_currency' => $to];

                    if ($onlyMissing && ExchangeRate::where($pair)->exists()) {
                        continue;
                    }

                    // 1 FROM = (rate[TO] / rate[FROM]) TO
                    $rate = (float) $rates[$to] / (float) $rates[$from];

                    ExchangeRate::updateOrCreate($pair, [
                        'rate' => round($rate, 6),
                        'fetched_at' => $now,
                    ]);

                    $stored++;
                }
            }
        });

        return $stored;
    }
}
