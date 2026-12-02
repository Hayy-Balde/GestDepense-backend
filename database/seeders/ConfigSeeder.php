<?php

namespace Database\Seeders;

use App\Models\AccountType;
use App\Models\BillingCycle;
use App\Models\Currency;
use App\Models\DebtType;
use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

/**
 * Listes de configuration. `firstOrCreate` : une entrée déjà présente (et
 * peut-être modifiée depuis l'administration) n'est jamais écrasée.
 */
class ConfigSeeder extends Seeder
{
    public function run(): void
    {
        $this->accountTypes();
        $this->paymentMethods();
        $this->billingCycles();
        $this->debtTypes();
        $this->currencies();
    }

    protected function accountTypes(): void
    {
        $types = [
            ['value' => 'bank', 'label' => 'Compte Bancaire', 'icon' => 'building-2', 'color' => '#4F46E5'],
            ['value' => 'cash', 'label' => 'Espèces', 'icon' => 'banknote', 'color' => '#16A34A'],
            ['value' => 'mobile_money', 'label' => 'Mobile Money', 'icon' => 'smartphone', 'color' => '#F59E0B'],
            ['value' => 'wallet', 'label' => 'Portefeuille', 'icon' => 'wallet', 'color' => '#8B5CF6'],
            ['value' => 'crypto', 'label' => 'Crypto', 'icon' => 'bitcoin', 'color' => '#F97316'],
            ['value' => 'savings', 'label' => 'Épargne', 'icon' => 'piggy-bank', 'color' => '#EC4899'],
            ['value' => 'credit_card', 'label' => 'Carte de Crédit', 'icon' => 'credit-card', 'color' => '#0EA5E9'],
        ];

        foreach ($types as $index => $type) {
            AccountType::firstOrCreate(['value' => $type['value']], $type + ['sort_order' => $index]);
        }
    }

    protected function paymentMethods(): void
    {
        $methods = [
            ['value' => 'cash', 'label' => 'Espèces', 'icon' => 'banknote'],
            ['value' => 'bank_transfer', 'label' => 'Virement Bancaire', 'icon' => 'building-2'],
            ['value' => 'mobile_money', 'label' => 'Mobile Money', 'icon' => 'smartphone'],
            ['value' => 'credit_card', 'label' => 'Carte de Crédit', 'icon' => 'credit-card'],
            ['value' => 'debit_card', 'label' => 'Carte de Débit', 'icon' => 'credit-card'],
            ['value' => 'check', 'label' => 'Chèque', 'icon' => 'receipt'],
            ['value' => 'other', 'label' => 'Autre', 'icon' => 'more-horizontal'],
        ];

        foreach ($methods as $index => $method) {
            PaymentMethod::firstOrCreate(['value' => $method['value']], $method + ['sort_order' => $index]);
        }
    }

    protected function billingCycles(): void
    {
        $cycles = [
            ['value' => 'weekly', 'label' => 'Hebdomadaire'],
            ['value' => 'monthly', 'label' => 'Mensuel'],
            ['value' => 'quarterly', 'label' => 'Trimestriel'],
            ['value' => 'yearly', 'label' => 'Annuel'],
        ];

        foreach ($cycles as $index => $cycle) {
            BillingCycle::firstOrCreate(['value' => $cycle['value']], $cycle + ['sort_order' => $index]);
        }
    }

    protected function debtTypes(): void
    {
        $types = [
            ['value' => 'lent', 'label' => 'Prêté'],
            ['value' => 'borrowed', 'label' => 'Emprunté'],
        ];

        foreach ($types as $index => $type) {
            DebtType::firstOrCreate(['value' => $type['value']], $type + ['sort_order' => $index]);
        }
    }

    protected function currencies(): void
    {
        $currencies = [
            ['code' => 'GNF', 'name' => 'Franc Guinéen', 'symbol' => 'FG', 'decimal_places' => 0],
            ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2],
            ['code' => 'USD', 'name' => 'Dollar US', 'symbol' => '$', 'decimal_places' => 2],
            ['code' => 'GBP', 'name' => 'Livre Sterling', 'symbol' => '£', 'decimal_places' => 2],
            ['code' => 'XOF', 'name' => 'Franc CFA', 'symbol' => 'FCFA', 'decimal_places' => 0],
        ];

        foreach ($currencies as $currency) {
            Currency::firstOrCreate(['code' => $currency['code']], $currency);
        }
    }
}
