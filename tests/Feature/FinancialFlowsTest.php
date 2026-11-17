<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetCategory;
use App\Models\Caisse;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Non-régression des flux d'argent : chaque test vérifie le solde de chaque
 * compte/caisse touché, et qu'un refus ne laisse aucune écriture partielle.
 */
class FinancialFlowsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['EUR', 'USD'] as $code) {
            Currency::create(['code' => $code, 'name' => $code, 'symbol' => $code, 'decimal_places' => 2]);
        }

        $this->user = User::factory()->create();
        $this->actingAs($this->user, 'sanctum');
    }

    private function account(float $balance, string $currency = 'EUR'): Account
    {
        return Account::create([
            'user_id' => $this->user->id,
            'name' => 'Compte '.Str::random(5),
            'type' => 'bank',
            'balance' => $balance,
            'currency_code' => $currency,
        ]);
    }

    private function category(): Category
    {
        return Category::create(['user_id' => $this->user->id, 'name' => 'Cat '.Str::random(5), 'type' => 'expense']);
    }

    private function balance(Account $account): float
    {
        return (float) $account->fresh()->balance;
    }

    // --- Transferts ---------------------------------------------------------

    public function test_transfer_moves_money_between_two_accounts(): void
    {
        $from = $this->account(500);
        $to = $this->account(100);

        $this->postJson("/api/v1/accounts/{$from->id}/transfer", [
            'amount' => 200, 'to_type' => 'account', 'to_id' => $to->id,
        ])->assertOk();

        $this->assertEqualsWithDelta(300, $this->balance($from), 0.001);
        $this->assertEqualsWithDelta(300, $this->balance($to), 0.001);
    }

    public function test_transfer_cannot_overdraw_the_source_account(): void
    {
        $from = $this->account(50);
        $to = $this->account(0);

        $this->postJson("/api/v1/accounts/{$from->id}/transfer", [
            'amount' => 80, 'to_type' => 'account', 'to_id' => $to->id,
        ])->assertUnprocessable();

        $this->assertEqualsWithDelta(50, $this->balance($from), 0.001);
        $this->assertEqualsWithDelta(0, $this->balance($to), 0.001);
    }

    public function test_transfer_to_another_users_account_is_not_found(): void
    {
        $from = $this->account(500);
        $foreign = Account::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Autre', 'type' => 'bank', 'balance' => 0, 'currency_code' => 'EUR',
        ]);

        $this->postJson("/api/v1/accounts/{$from->id}/transfer", [
            'amount' => 10, 'to_type' => 'account', 'to_id' => $foreign->id,
        ])->assertNotFound();

        $this->assertEqualsWithDelta(500, $this->balance($from), 0.001);
        $this->assertEqualsWithDelta(0, (float) $foreign->fresh()->balance, 0.001);
    }

    // --- Devises ------------------------------------------------------------

    public function test_cross_currency_transfer_uses_the_stored_rate(): void
    {
        app(ExchangeRateService::class)->storeFromBase('EUR', ['USD' => 1.25]);
        $eur = $this->account(1000, 'EUR');
        $usd = $this->account(0, 'USD');

        $this->postJson("/api/v1/accounts/{$eur->id}/transfer", [
            'amount' => 100, 'to_type' => 'account', 'to_id' => $usd->id,
        ])->assertOk();

        $this->assertEqualsWithDelta(900, $this->balance($eur), 0.001);
        $this->assertEqualsWithDelta(125, $this->balance($usd), 0.001);
    }

    public function test_cross_currency_transfer_without_rate_is_refused_atomically(): void
    {
        $eur = $this->account(1000, 'EUR');
        $usd = $this->account(0, 'USD');

        $this->postJson("/api/v1/accounts/{$eur->id}/transfer", [
            'amount' => 100, 'to_type' => 'account', 'to_id' => $usd->id,
        ])->assertUnprocessable();

        $this->assertEqualsWithDelta(1000, $this->balance($eur), 0.001);
        $this->assertEqualsWithDelta(0, $this->balance($usd), 0.001);
    }

    // --- Caisses ------------------------------------------------------------

    public function test_caisse_lifecycle_fund_spend_and_close(): void
    {
        $account = $this->account(1000);
        $category = $this->category();

        $caisseId = $this->postJson('/api/v1/caisses', [
            'name' => 'Courses', 'budget_amount' => 200, 'source_account_id' => $account->id,
        ])->assertCreated()->json('caisse.id');

        $this->assertEqualsWithDelta(800, $this->balance($account), 0.001);

        $this->postJson("/api/v1/caisses/{$caisseId}/fund", [
            'source_account_id' => $account->id, 'amount' => 50,
        ])->assertOk();
        $this->assertEqualsWithDelta(750, $this->balance($account), 0.001);

        $expense = [
            'title' => 'Marché', 'date' => '2026-03-01', 'caisse_id' => $caisseId,
            'category_id' => $category->id, 'currency_code' => 'EUR',
        ];

        $this->postJson('/api/v1/expenses', $expense + ['amount' => 100])->assertCreated();
        // Le reste de la caisse (150) ne couvre pas 200 : refus, rien d'écrit.
        $this->postJson('/api/v1/expenses', $expense + ['amount' => 200])->assertUnprocessable();

        $caisse = Caisse::find($caisseId);
        $this->assertEqualsWithDelta(100, (float) $caisse->spent_amount, 0.001);
        $this->assertSame(1, Expense::where('caisse_id', $caisseId)->count());

        // À la clôture, le reliquat (150) revient sur le compte.
        $this->postJson("/api/v1/caisses/{$caisseId}/close", ['account_id' => $account->id])->assertOk();
        $this->assertEqualsWithDelta(900, $this->balance($account), 0.001);
    }

    // --- Budgets ------------------------------------------------------------

    public function test_budget_tracks_expenses_and_reverts_on_delete(): void
    {
        $account = $this->account(1000);
        $category = $this->category();

        $this->postJson('/api/v1/budgets', [
            'month' => 3, 'year' => 2026, 'total_budget' => 500,
            'categories' => [['category_id' => $category->id, 'allocated_amount' => 300]],
        ])->assertCreated();

        $expenseId = $this->postJson('/api/v1/expenses', [
            'title' => 'Plein', 'amount' => 120, 'date' => '2026-03-10', 'account_id' => $account->id,
            'category_id' => $category->id, 'currency_code' => 'EUR',
        ])->assertCreated()->json('expense.id');

        $line = fn () => BudgetCategory::where('category_id', $category->id)
            ->where('budget_id', Budget::where('user_id', $this->user->id)->value('id'))
            ->first();

        $this->assertEqualsWithDelta(120, (float) $line()->spent_amount, 0.001);
        $this->assertEqualsWithDelta(880, $this->balance($account), 0.001);

        $this->deleteJson("/api/v1/expenses/{$expenseId}")->assertSuccessful();

        $this->assertEqualsWithDelta(0, (float) $line()->spent_amount, 0.001);
        $this->assertEqualsWithDelta(1000, $this->balance($account), 0.001);
    }

    // --- Factures -----------------------------------------------------------

    public function test_issued_invoice_partial_then_full_payment(): void
    {
        $account = $this->account(0);

        $invoiceId = $this->postJson('/api/v1/invoices', [
            'direction' => 'issued', 'counterparty' => 'Client', 'amount' => 300,
            'currency_code' => 'EUR', 'issue_date' => '2026-03-01', 'account_id' => $account->id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/invoices/{$invoiceId}/payments", [
            'amount' => 100, 'date' => '2026-03-05', 'account_id' => $account->id,
        ])->assertSuccessful();

        $this->assertEqualsWithDelta(200, (float) Invoice::find($invoiceId)->remaining_amount, 0.001);
        $this->assertEqualsWithDelta(100, $this->balance($account), 0.001);

        // Un paiement supérieur au reste dû est refusé.
        $this->postJson("/api/v1/invoices/{$invoiceId}/payments", [
            'amount' => 250, 'date' => '2026-03-06', 'account_id' => $account->id,
        ])->assertUnprocessable();

        $this->postJson("/api/v1/invoices/{$invoiceId}/payments", [
            'amount' => 200, 'date' => '2026-03-07', 'account_id' => $account->id,
        ])->assertSuccessful();

        $invoice = Invoice::find($invoiceId);
        $this->assertEqualsWithDelta(0, (float) $invoice->remaining_amount, 0.001);
        $this->assertSame('paid', $invoice->status);
        $this->assertEqualsWithDelta(300, $this->balance($account), 0.001);
    }

    // --- Abonnements --------------------------------------------------------

    public function test_subscription_payment_debits_account_and_advances_due_date(): void
    {
        $account = $this->account(100);

        $subId = $this->postJson('/api/v1/subscriptions', [
            'name' => 'Streaming', 'amount' => 15, 'currency_code' => 'EUR',
            'billing_cycle' => 'monthly', 'next_billing_date' => '2026-03-01',
            'account_id' => $account->id, 'is_active' => true,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/subscriptions/{$subId}/pay")->assertSuccessful();

        $this->assertEqualsWithDelta(85, $this->balance($account), 0.001);
        $this->assertSame('2026-04-01', Subscription::find($subId)->next_billing_date->toDateString());
    }

    public function test_subscription_payment_cannot_overdraw(): void
    {
        $account = $this->account(10);

        $subId = $this->postJson('/api/v1/subscriptions', [
            'name' => 'Logiciel', 'amount' => 50, 'currency_code' => 'EUR',
            'billing_cycle' => 'monthly', 'next_billing_date' => '2026-03-01',
            'account_id' => $account->id, 'is_active' => true,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/subscriptions/{$subId}/pay")->assertUnprocessable();

        $this->assertEqualsWithDelta(10, $this->balance($account), 0.001);
        $this->assertSame('2026-03-01', Subscription::find($subId)->next_billing_date->toDateString());
    }

    // --- Agrégats multi-devises ---------------------------------------------

    public function test_dashboard_totals_are_converted_to_the_profile_currency(): void
    {
        app(ExchangeRateService::class)->storeFromBase('EUR', ['USD' => 1.25]);
        $this->user->update(['currency_code' => 'EUR']);
        $eur = $this->account(700, 'EUR');
        $this->account(125, 'USD');
        $category = $this->category();

        $this->postJson('/api/v1/expenses', [
            'title' => 'Hôtel', 'amount' => 50, 'date' => now()->toDateString(), 'account_id' => $eur->id,
            'category_id' => $category->id, 'currency_code' => 'USD',
        ])->assertCreated();

        $response = $this->getJson('/api/v1/dashboard?month='.now()->month.'&year='.now()->year)->assertOk();

        // 700 EUR + 125 USD (= 100 EUR) - 50 USD (= 40 EUR) = 760 EUR.
        $this->assertEqualsWithDelta(760, $response->json('available_balance'), 0.01);
        $this->assertEqualsWithDelta(40, $response->json('total_expenses'), 0.01);
        $this->assertSame('EUR', $response->json('currency_code'));
        $this->assertSame([], $response->json('missing_rates'));
    }

    public function test_dashboard_flags_currencies_without_rate_instead_of_mixing_them(): void
    {
        $this->user->update(['currency_code' => 'EUR']);
        $this->account(500, 'EUR');
        $this->account(999, 'USD');

        $response = $this->getJson('/api/v1/dashboard')->assertOk();

        $this->assertEqualsWithDelta(500, $response->json('available_balance'), 0.01);
        $this->assertSame(['USD->EUR'], $response->json('missing_rates'));
    }

    public function test_caisse_expense_is_converted_and_not_attached_to_an_account(): void
    {
        app(ExchangeRateService::class)->storeFromBase('EUR', ['USD' => 1.25]);
        $account = $this->account(1000);
        $category = $this->category();

        $caisseId = $this->postJson('/api/v1/caisses', [
            'name' => 'Voyage', 'budget_amount' => 200, 'source_account_id' => $account->id,
        ])->assertCreated()->json('caisse.id');

        $expense = $this->postJson('/api/v1/expenses', [
            'title' => 'Taxi', 'amount' => 25, 'date' => '2026-03-01',
            'caisse_id' => $caisseId, 'account_id' => $account->id,
            'category_id' => $category->id, 'currency_code' => 'USD',
        ])->assertCreated()->json('expense');

        $this->assertNull($expense['account_id']);
        // 25 USD = 20 EUR, imputés dans la devise de la caisse.
        $this->assertEqualsWithDelta(20, (float) Caisse::find($caisseId)->spent_amount, 0.001);
        $this->assertEqualsWithDelta(800, $this->balance($account), 0.001);

        $this->deleteJson("/api/v1/expenses/{$expense['id']}")->assertSuccessful();
        $this->assertEqualsWithDelta(0, (float) Caisse::find($caisseId)->spent_amount, 0.001);
    }

    public function test_deleting_an_account_keeps_the_expense_history(): void
    {
        $account = $this->account(100);
        $other = $this->account(0);
        $category = $this->category();

        $this->postJson('/api/v1/expenses', [
            'title' => 'Ancienne', 'amount' => 10, 'date' => '2026-03-01', 'account_id' => $account->id,
            'category_id' => $category->id, 'currency_code' => 'EUR',
        ])->assertCreated();

        $this->deleteJson("/api/v1/accounts/{$account->id}", ['mode' => 'redirect', 'account_id' => $other->id])
            ->assertNoContent();

        $this->assertSame(1, Expense::where('title', 'Ancienne')->whereNull('account_id')->count());
    }
}
