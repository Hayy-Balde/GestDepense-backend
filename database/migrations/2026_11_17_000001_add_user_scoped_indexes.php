<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index des requêtes les plus fréquentes : toutes les listes sont filtrées
 * par utilisateur, puis par date ou période. PostgreSQL n'indexe pas
 * automatiquement les clés étrangères : sans ces index, chaque liste
 * parcourait la table entière.
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> */
    private array $indexes = [
        'expenses' => ['expenses_user_date_index' => ['user_id', 'date']],
        'incomes' => ['incomes_user_date_index' => ['user_id', 'date']],
        'accounts' => ['accounts_user_index' => ['user_id']],
        'caisses' => ['caisses_user_index' => ['user_id']],
        'budgets' => ['budgets_user_period_index' => ['user_id', 'month', 'year']],
        'subscriptions' => ['subscriptions_user_next_billing_index' => ['user_id', 'next_billing_date']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($columns, $name): void {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (! Schema::hasIndex($table, $name)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                    $blueprint->dropIndex($name);
                });
            }
        }
    }
};
