<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /expenses` pagine par 15 ; `per_page` permet d'en demander plus
 * (détail d'un budget), dans une limite de 200.
 */
class ExpenseIndexPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function seedExpenses(User $user, int $count): Category
    {
        $account = Account::create([
            'user_id' => $user->id, 'name' => 'Compte', 'type' => 'bank',
            'balance' => 100000, 'currency_code' => 'EUR',
        ]);
        $category = Category::create(['user_id' => $user->id, 'name' => 'Courses', 'type' => 'expense']);

        for ($i = 0; $i < $count; $i++) {
            Expense::create([
                'user_id' => $user->id, 'account_id' => $account->id, 'category_id' => $category->id,
                'amount' => 1, 'title' => "Dépense {$i}", 'date' => now()->toDateString(), 'currency_code' => 'EUR',
            ]);
        }

        return $category;
    }

    public function test_defaults_to_fifteen_per_page(): void
    {
        $user = User::factory()->create();
        $this->seedExpenses($user, 20);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/expenses')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('total', 20)
            ->assertJsonPath('last_page', 2);
    }

    public function test_per_page_returns_every_expense_of_the_category(): void
    {
        $user = User::factory()->create();
        $category = $this->seedExpenses($user, 20);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/expenses?'.http_build_query([
            'category_id' => $category->id,
            'month' => now()->month,
            'year' => now()->year,
            'per_page' => 200,
        ]))
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('last_page', 1);
    }

    public function test_per_page_is_capped(): void
    {
        $user = User::factory()->create();
        $this->seedExpenses($user, 1);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/expenses?per_page=100000')
            ->assertOk()
            ->assertJsonPath('per_page', 200);
    }
}
