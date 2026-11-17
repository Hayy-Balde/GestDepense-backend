<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetCategory;
use App\Models\Caisse;
use App\Models\Expense;
use App\Models\Movement;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    public function __construct(
        protected CurrencyConverter $currencyConverter,
        protected MovementService $movements
    ) {}

    public function createExpense(array $data)
    {
        return DB::transaction(function () use ($data) {
            // Les comptes/caisses sont verrouillés AVANT l'insertion : l'INSERT
            // prend un verrou `KEY SHARE` sur la ligne référencée par la clé
            // étrangère. Deux créations simultanées qui insèrent d'abord puis
            // demandent `FOR UPDATE` s'attendent mutuellement (deadlock 40P01).
            $caisseId = $data['caisse_id'] ?? null;
            $accountId = ! $caisseId && ! empty($data['account_id']) ? $data['account_id'] : null;

            // Une dépense payée par une caisse n'est débitée que de la caisse :
            // garder le compte présélectionné dans le formulaire la ferait
            // apparaître, à tort, comme une dépense de ce compte.
            if ($caisseId) {
                $data['account_id'] = null;
            }

            $accounts = $this->lockAccounts([$accountId]);
            $caisses = $this->lockCaisses([$caisseId]);

            $expense = Expense::create($data);

            if ($accountId) {
                $account = $accounts[$accountId] ?? null;

                if (! $account) {
                    throw new ModelNotFoundException;
                }

                $amount = $this->convertToAccountCurrency((float) $expense->amount, $expense->currency_code, $account);
                $account->decrement('balance', $amount);

                $this->movements->record([
                    'user_id' => $expense->user_id,
                    'type' => Movement::TYPE_EXPENSE,
                    'from_type' => 'account',
                    'from_id' => $expense->account_id,
                    'amount' => $amount,
                    'currency_code' => $account->currency_code,
                    'label' => "Dépense : {$expense->title}",
                ]);
            }

            if ($caisseId) {
                $caisse = $caisses[$caisseId] ?? null;

                if (! $caisse) {
                    throw new ModelNotFoundException;
                }

                $this->movements->spendFromCaisse($expense->user_id, $caisse, $this->toCaisseCurrency((float) $expense->amount, $expense->currency_code, $caisse), "Dépense : {$expense->title}");
            }

            $this->applyToBudgetChange(
                $expense->user_id,
                $expense->category_id,
                (int) $expense->date->month,
                (int) $expense->date->year,
                (float) $expense->amount,
                +1,
                $expense->currency_code,
            );

            return $expense;
        });
    }

    public function deleteExpense(string $id)
    {
        return DB::transaction(function () use ($id) {
            $expense = Expense::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($expense->account_id && ! $expense->caisse_id) {
                $accounts = $this->lockAccounts([$expense->account_id]);
                $account = $accounts[$expense->account_id] ?? null;

                if (! $account) {
                    throw new ModelNotFoundException;
                }

                $amount = $this->convertToAccountCurrency((float) $expense->amount, $expense->currency_code, $account);
                $account->increment('balance', $amount);

                $this->movements->record([
                    'user_id' => $expense->user_id,
                    'type' => Movement::TYPE_EXPENSE,
                    'to_type' => 'account',
                    'to_id' => $expense->account_id,
                    'amount' => $amount,
                    'currency_code' => $account->currency_code,
                    'label' => "Suppression de dépense : {$expense->title}",
                ]);
            }

            if ($expense->caisse_id) {
                $caisses = $this->lockCaisses([$expense->caisse_id]);
                $caisse = $caisses[$expense->caisse_id] ?? null;

                if (! $caisse) {
                    throw new ModelNotFoundException;
                }

                $this->movements->revertExpenseFromCaisse($expense->user_id, $caisse, $this->toCaisseCurrency((float) $expense->amount, $expense->currency_code, $caisse), "Suppression de dépense : {$expense->title}");
            }

            $this->applyToBudgetChange(
                $expense->user_id,
                $expense->category_id,
                (int) $expense->date->month,
                (int) $expense->date->year,
                (float) $expense->amount,
                -1,
                $expense->currency_code,
            );

            return $expense->delete();
        });
    }

    public function updateExpense(string $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $expense = Expense::whereKey($id)->lockForUpdate()->firstOrFail();

            // Défense en profondeur : même avec une liste blanche côté contrôleur,
            // on refuse toute tentative de changer le propriétaire de la ligne.
            // Sans cela, un `PUT` mal contraint déplaçait la dépense (et son
            // impact budgétaire) vers le compte d'un autre utilisateur.
            $data['user_id'] = $expense->user_id;

            $oldAccountId = $expense->account_id;
            $oldCaisseId = $expense->caisse_id;
            $oldAmount = (float) $expense->amount;
            $oldCurrency = $expense->currency_code;
            $oldUserId = $expense->user_id;
            $oldCategoryId = $expense->category_id;
            $oldMonth = (int) $expense->date->month;
            $oldYear = (int) $expense->date->year;

            // Valeurs préparées sans écriture : l'UPDATE d'une clé étrangère
            // prendrait un verrou `KEY SHARE` sur le nouveau compte/caisse
            // avant notre `FOR UPDATE` (risque de deadlock).
            $expense->fill($data);

            if ($expense->caisse_id) {
                $expense->account_id = null;
            }

            $newAccountId = $expense->account_id;
            $newCaisseId = $expense->caisse_id;
            $newAmount = (float) $expense->amount;
            $newCurrency = $expense->currency_code;
            $newCategoryId = $expense->category_id;
            $newMonth = (int) $expense->date->month;
            $newYear = (int) $expense->date->year;

            $fundingChanged = $oldAccountId !== $newAccountId
                || $oldCaisseId !== $newCaisseId
                || $oldAmount !== $newAmount
                || $oldCurrency !== $newCurrency;

            // Verrouille tous les comptes/caisses concernés en une fois, dans
            // un ordre stable, avant de toucher aux soldes.
            $accounts = $this->lockAccounts([$oldAccountId, $newAccountId]);
            $caisses = $this->lockCaisses([$oldCaisseId, $newCaisseId]);

            $expense->save();

            // Restore old account balance (only if the old expense was account-funded)
            if ($oldAccountId && ! $oldCaisseId) {
                $account = $accounts[$oldAccountId] ?? null;
                if ($account) {
                    $amount = $this->convertToAccountCurrency($oldAmount, $oldCurrency, $account);
                    $account->increment('balance', $amount);

                    if ($fundingChanged) {
                        $this->movements->record([
                            'user_id' => $expense->user_id,
                            'type' => Movement::TYPE_EXPENSE,
                            'to_type' => 'account',
                            'to_id' => $account->id,
                            'amount' => $amount,
                            'currency_code' => $account->currency_code,
                            'label' => "Correction de dépense : {$expense->title}",
                        ]);
                    }
                }
            }

            // Apply new account balance (only if the new expense is account-funded)
            if ($newAccountId && ! $newCaisseId) {
                $account = $accounts[$newAccountId] ?? null;
                if ($account) {
                    $amount = $this->convertToAccountCurrency($newAmount, $newCurrency, $account);
                    $account->decrement('balance', $amount);

                    if ($fundingChanged) {
                        $this->movements->record([
                            'user_id' => $expense->user_id,
                            'type' => Movement::TYPE_EXPENSE,
                            'from_type' => 'account',
                            'from_id' => $account->id,
                            'amount' => $amount,
                            'currency_code' => $account->currency_code,
                            'label' => "Dépense : {$expense->title}",
                        ]);
                    }
                }
            }

            // Revert old caisse
            if ($oldCaisseId && ($oldCaisseId !== $newCaisseId || $oldAmount !== $newAmount || $oldCurrency !== $newCurrency)) {
                $oldCaisse = $caisses[$oldCaisseId] ?? null;
                if ($oldCaisse) {
                    $this->movements->revertExpenseFromCaisse($expense->user_id, $oldCaisse, $this->toCaisseCurrency($oldAmount, $oldCurrency, $oldCaisse), "Correction de dépense : {$expense->title}");
                }
            }

            // Apply new caisse
            if ($newCaisseId) {
                if (! ($newCaisseId === $oldCaisseId && $oldAmount === $newAmount && $oldCurrency === $newCurrency)) {
                    $newCaisse = $caisses[$newCaisseId] ?? null;

                    if (! $newCaisse) {
                        throw new ModelNotFoundException;
                    }

                    $this->movements->spendFromCaisse($expense->user_id, $newCaisse, $this->toCaisseCurrency($newAmount, $newCurrency, $newCaisse), "Dépense : {$expense->title}");
                }
            }

            // Sync budget category: revert old, apply new
            $this->applyToBudgetChange($oldUserId, $oldCategoryId, $oldMonth, $oldYear, $oldAmount, -1, $oldCurrency);
            $this->applyToBudgetChange($expense->user_id, $newCategoryId, $newMonth, $newYear, $newAmount, +1, $newCurrency);

            return $expense;
        });
    }

    /**
     * @param  array<int, string|null>  $ids
     * @return array<string, Account>
     */
    protected function lockAccounts(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            $ids,
            static fn (?string $id): bool => $id !== null && $id !== '',
        )));

        if ($ids === []) {
            return [];
        }

        return Account::whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  array<int, string|null>  $ids
     * @return array<string, Caisse>
     */
    protected function lockCaisses(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            $ids,
            static fn (?string $id): bool => $id !== null && $id !== '',
        )));

        if ($ids === []) {
            return [];
        }

        return Caisse::whereIn('id', $ids)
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

    /**
     * Montant d'une dépense exprimé dans la devise de la caisse qui la paie.
     */
    protected function toCaisseCurrency(float $amount, ?string $from, Caisse $caisse): float
    {
        $to = $caisse->currency_code;

        if (! $from || ! $to || $from === $to) {
            return $amount;
        }

        return $this->currencyConverter->convert($amount, $from, $to);
    }

    /**
     * Les budgets sont exprimés dans la devise du profil : une dépense dans
     * une autre devise est convertie avant d'être imputée.
     */
    protected function applyToBudgetChange(string $userId, string $categoryId, int $month, int $year, float $amount, int $sign, ?string $currency = null): void
    {
        $amount = app(ReportingCurrency::class)->convert($amount, $currency, $userId);

        if ($amount <= 0) {
            return;
        }

        $budget = Budget::where('user_id', $userId)
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        if (! $budget) {
            return;
        }

        $budgetCategory = BudgetCategory::where('budget_id', $budget->id)
            ->where('category_id', $categoryId)
            ->first();

        if (! $budgetCategory) {
            if ($sign < 0) {
                return;
            }
            $budgetCategory = BudgetCategory::create([
                'budget_id' => $budget->id,
                'category_id' => $categoryId,
                'allocated_amount' => 0,
                'spent_amount' => 0,
            ]);
        }

        $delta = round($amount * $sign, 2);
        $newSpent = max(0, (float) $budgetCategory->spent_amount + $delta);
        $budgetCategory->update(['spent_amount' => $newSpent]);
    }
}
