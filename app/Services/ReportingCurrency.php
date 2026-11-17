<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Agrégation de montants multi-devises dans la devise de l'utilisateur.
 *
 * Additionner 100 EUR et 100 USD donne 200 « quelque chose » : un total ne
 * veut rien dire tant que chaque montant n'est pas converti dans une devise
 * commune. Ce service convertit tout dans la devise du profil.
 *
 * Contrairement à CurrencyConverter (qui refuse une opération sans taux), un
 * tableau de bord ne doit pas tomber en erreur : un montant sans taux est
 * exclu du total et sa devise est signalée via `missing()`.
 *
 * Instance unique par requête (voir AppServiceProvider).
 */
class ReportingCurrency
{
    /** @var array<string, string> */
    private array $userCurrencies = [];

    /** @var array<string, true> */
    private array $missing = [];

    public function __construct(private readonly CurrencyConverter $converter) {}

    public function of(string $userId): string
    {
        return $this->userCurrencies[$userId] ??= User::whereKey($userId)->value('currency_code') ?? 'EUR';
    }

    public function convert(float $amount, ?string $from, string $userId): float
    {
        $to = $this->of($userId);

        if ($amount == 0.0 || $from === null || $from === '' || $from === $to) {
            return $amount;
        }

        try {
            return $this->converter->convert($amount, $from, $to);
        } catch (BusinessException) {
            $this->missing["{$from}->{$to}"] = true;

            return 0.0;
        }
    }

    /**
     * Somme d'une colonne, regroupée par devise puis convertie.
     */
    public function sum(EloquentBuilder|QueryBuilder $query, string $userId, string $amountColumn = 'amount', string $currencyColumn = 'currency_code'): float
    {
        $rows = (clone $query)
            ->reorder()
            ->selectRaw("{$currencyColumn} as cur, SUM({$amountColumn}) as total")
            ->groupBy($currencyColumn)
            ->toBase()
            ->get();

        $total = 0.0;

        foreach ($rows as $row) {
            $total += $this->convert((float) $row->total, $row->cur, $userId);
        }

        return round($total, 2);
    }

    /**
     * Somme convertie, regroupée par une colonne (catégorie, type…).
     *
     * @return Collection<string, \stdClass> objets {key, total, cnt}
     */
    public function sumBy(EloquentBuilder|QueryBuilder $query, string $groupColumn, string $userId, string $amountColumn = 'amount', string $currencyColumn = 'currency_code'): Collection
    {
        $rows = (clone $query)
            ->reorder()
            ->selectRaw("{$groupColumn} as grp, {$currencyColumn} as cur, SUM({$amountColumn}) as total, COUNT(*) as cnt")
            ->groupBy($groupColumn, $currencyColumn)
            ->toBase()
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $key = (string) $row->grp;
            if (! isset($grouped[$key])) {
                $item = new \stdClass;
                $item->key = $key;
                $item->total = 0.0;
                $item->cnt = 0;
                $grouped[$key] = $item;
            }
            $grouped[$key]->total += $this->convert((float) $row->total, $row->cur, $userId);
            $grouped[$key]->cnt += (int) $row->cnt;
        }

        foreach ($grouped as $item) {
            $item->total = round($item->total, 2);
        }

        return collect($grouped);
    }

    /**
     * Paires sans taux rencontrées pendant la requête (ex. « USD->GNF »).
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return array_keys($this->missing);
    }
}
