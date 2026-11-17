<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Income;
use App\Models\Movement;
use Illuminate\Support\Facades\DB;

class IncomeService
{
    public function __construct(
        protected CurrencyConverter $currencyConverter,
        protected MovementService $movements
    ) {}

    public function createIncome(array $data)
    {
        return DB::transaction(function () use ($data) {
            // Le compte est verrouillé avant l'écriture : deux revenus
            // simultanés ne peuvent plus lire le même solde et le créditer
            // chacun de leur montant.
            $account = isset($data['account_id'])
                ? $this->lockAccount($data['account_id'], $data['user_id'])
                : null;

            $income = Income::create($data);

            if ($account) {
                $amount = $this->convertToAccountCurrency((float) $income->amount, $income->currency_code, $account);
                $account->increment('balance', $amount);

                $this->movements->record([
                    'user_id' => $income->user_id,
                    'type' => Movement::TYPE_INCOME,
                    'to_type' => 'account',
                    'to_id' => $account->id,
                    'amount' => $amount,
                    'currency_code' => $account->currency_code,
                    'label' => "Revenu : {$income->title}",
                ]);
            }

            return $income;
        });
    }

    public function updateIncome(Income $income, array $data)
    {
        return DB::transaction(function () use ($income, $data) {
            $income = Income::whereKey($income->getKey())->lockForUpdate()->firstOrFail();

            unset($data['source_type'], $data['user_id']);

            $oldAccountId = $income->account_id;
            $oldAmount = (float) $income->amount;
            $oldCurrency = $income->currency_code;

            // On prépare les nouvelles valeurs sans les enregistrer, afin de
            // verrouiller les deux comptes concernés avant de toucher aux
            // soldes. L'ordre des verrous est stable (id croissant).
            $income->fill($data);

            $newAccountId = $income->account_id;
            $newAmount = (float) $income->amount;
            $newCurrency = $income->currency_code;

            $accounts = $this->lockAccounts(
                [$oldAccountId, $newAccountId],
                $income->user_id,
            );

            $income->save();

            $fundingChanged = $oldAccountId !== $newAccountId
                || $oldAmount !== $newAmount
                || $oldCurrency !== $newCurrency;

            if ($oldAccountId) {
                $account = $accounts[$oldAccountId] ?? null;
                if ($account) {
                    $amount = $this->convertToAccountCurrency($oldAmount, $oldCurrency, $account);
                    $account->decrement('balance', $amount);

                    if ($fundingChanged) {
                        $this->movements->record([
                            'user_id' => $income->user_id,
                            'type' => Movement::TYPE_INCOME,
                            'from_type' => 'account',
                            'from_id' => $account->id,
                            'amount' => $amount,
                            'currency_code' => $account->currency_code,
                            'label' => "Correction de revenu : {$income->title}",
                        ]);
                    }
                }
            }

            if ($newAccountId) {
                $account = $accounts[$newAccountId] ?? null;
                if ($account) {
                    $amount = $this->convertToAccountCurrency($newAmount, $newCurrency, $account);
                    $account->increment('balance', $amount);

                    if ($fundingChanged) {
                        $this->movements->record([
                            'user_id' => $income->user_id,
                            'type' => Movement::TYPE_INCOME,
                            'to_type' => 'account',
                            'to_id' => $account->id,
                            'amount' => $amount,
                            'currency_code' => $account->currency_code,
                            'label' => "Revenu : {$income->title}",
                        ]);
                    }
                }
            }

            return $income;
        });
    }

    public function deleteIncome(Income $income)
    {
        return DB::transaction(function () use ($income) {
            $income = Income::whereKey($income->getKey())->lockForUpdate()->firstOrFail();

            if ($income->account_id) {
                $account = $this->lockAccount($income->account_id, $income->user_id);
                $amount = $this->convertToAccountCurrency((float) $income->amount, $income->currency_code, $account);
                $account->decrement('balance', $amount);

                $this->movements->record([
                    'user_id' => $income->user_id,
                    'type' => Movement::TYPE_INCOME,
                    'from_type' => 'account',
                    'from_id' => $account->id,
                    'amount' => $amount,
                    'currency_code' => $account->currency_code,
                    'label' => "Suppression de revenu : {$income->title}",
                ]);
            }

            return $income->delete();
        });
    }

    /**
     * Verrouille un compte et vérifie qu'il appartient bien au propriétaire du
     * revenu. Le scope tenant ne s'applique pas forcément hors requête HTTP.
     */
    protected function lockAccount(string $id, string $userId): Account
    {
        return Account::where('user_id', $userId)
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  array<int, string|null>  $ids
     * @return array<string, Account>
     */
    protected function lockAccounts(array $ids, string $userId): array
    {
        $ids = array_values(array_unique(array_filter(
            $ids,
            static fn (?string $id): bool => $id !== null && $id !== '',
        )));

        if ($ids === []) {
            return [];
        }

        return Account::where('user_id', $userId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();
    }

    protected function convertToAccountCurrency(float $amount, string $fromCurrency, Account $account): float
    {
        return $this->currencyConverter->convert($amount, $fromCurrency, $account->currency_code);
    }
}
