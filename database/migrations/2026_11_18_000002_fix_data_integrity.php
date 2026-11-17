<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cohérence du modèle de données.
 *
 * - Supprimer un compte effaçait en cascade tout l'historique de ses dépenses
 *   et revenus (rapports, analyses et budgets devenaient faux). Les opérations
 *   sont désormais conservées, détachées du compte.
 * - Une dépense payée par une caisse ne porte plus de compte : la caisse est
 *   la seule source débitée.
 * - Les montants des épargnes, caisses et dettes ont une devise obligatoire,
 *   sans laquelle aucune conversion n'est possible.
 * - Unicité des budgets mensuels, de leurs lignes et des paires de taux, dont
 *   le code dépend déjà (updateOrCreate).
 * - `onboarded_at` : date de fin du tutoriel de première connexion.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('expenses')->whereNotNull('caisse_id')->update(['account_id' => null]);

        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropForeign(['account_id']);
            $table->foreign('account_id')->references('id')->on('accounts')->nullOnDelete();
        });

        Schema::table('incomes', function (Blueprint $table): void {
            $table->dropForeign(['account_id']);
        });
        Schema::table('incomes', function (Blueprint $table): void {
            $table->uuid('account_id')->nullable()->change();
            $table->foreign('account_id')->references('id')->on('accounts')->nullOnDelete();
        });

        if (! Schema::hasColumn('savings', 'currency_code')) {
            Schema::table('savings', function (Blueprint $table): void {
                $table->string('currency_code', 3)->nullable()->after('current_amount');
            });
        }

        $this->backfillCurrency('savings', 'account_id');
        $this->backfillCurrency('caisses', 'source_account_id');
        $this->backfillCurrency('debts', 'account_id');

        foreach (['savings', 'caisses', 'debts'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->string('currency_code', 3)->nullable(false)->change();
            });
        }

        Schema::table('budgets', function (Blueprint $table): void {
            $table->unique(['user_id', 'month', 'year'], 'budgets_user_period_unique');
        });
        Schema::table('budget_categories', function (Blueprint $table): void {
            $table->unique(['budget_id', 'category_id'], 'budget_categories_budget_category_unique');
        });
        Schema::table('exchangerates', function (Blueprint $table): void {
            $table->unique(['from_currency', 'to_currency'], 'exchangerates_pair_unique');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('onboarded_at')->nullable()->after('email_verified_at');
        });

        // Les comptes existants déjà configurés (au moins un compte financier)
        // ne voient pas le tutoriel.
        DB::table('users')
            ->whereIn('id', DB::table('accounts')->select('user_id'))
            ->update(['onboarded_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('onboarded_at'));
        Schema::table('exchangerates', fn (Blueprint $t) => $t->dropUnique('exchangerates_pair_unique'));
        Schema::table('budget_categories', fn (Blueprint $t) => $t->dropUnique('budget_categories_budget_category_unique'));
        Schema::table('budgets', fn (Blueprint $t) => $t->dropUnique('budgets_user_period_unique'));
        Schema::table('savings', fn (Blueprint $t) => $t->dropColumn('currency_code'));
    }

    /**
     * Devise manquante : celle du compte lié, sinon celle de l'utilisateur.
     */
    private function backfillCurrency(string $table, string $accountColumn): void
    {
        DB::table($table)->whereNull('currency_code')->orderBy('id')->each(function ($row) use ($table, $accountColumn): void {
            $currency = ($row->{$accountColumn} ?? null)
                ? DB::table('accounts')->where('id', $row->{$accountColumn})->value('currency_code')
                : null;

            $currency ??= DB::table('users')->where('id', $row->user_id)->value('currency_code') ?? 'EUR';

            DB::table($table)->where('id', $row->id)->update(['currency_code' => $currency]);
        });
    }
};
