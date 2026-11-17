<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Account;
use App\Models\User;

/**
 * Devise par défaut à la création : celle du compte lié, sinon celle de
 * l'utilisateur. Un montant sans devise ne peut être ni converti ni agrégé.
 *
 * Le modèle déclare la colonne du compte lié via `$currencyAccountColumn`.
 */
trait DefaultsCurrency
{
    protected static function bootDefaultsCurrency(): void
    {
        static::creating(function ($model): void {
            if (! empty($model->currency_code)) {
                return;
            }

            $column = $model->currencyAccountColumn ?? 'account_id';
            $accountId = $model->{$column} ?? null;

            $model->currency_code = ($accountId ? Account::whereKey($accountId)->value('currency_code') : null)
                ?? User::whereKey($model->user_id)->value('currency_code')
                ?? 'EUR';
        });
    }
}
