<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetCategory;
use App\Models\Category;
use App\Models\Expense;
use App\Models\User;
use App\Support\DefaultCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Catégories propres à chaque utilisateur, générées à la création du compte.
 */
class CategoryTest extends TestCase
{
    use RefreshDatabase;

    private function defaultsCount(): int
    {
        return count(DefaultCategories::LIST['expense']) + count(DefaultCategories::LIST['income']);
    }

    private function cat(User $user, string $slug, string $type = 'expense'): Category
    {
        return Category::where('user_id', $user->id)->where('type', $type)->where('slug', $slug)->firstOrFail();
    }

    public function test_each_new_user_gets_its_own_default_categories(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->assertSame($this->defaultsCount(), Category::where('user_id', $alice->id)->count());
        $this->assertSame($this->defaultsCount(), Category::where('user_id', $bob->id)->count());
        $this->assertNotSame($this->cat($alice, 'transport')->id, $this->cat($bob, 'transport')->id);
        $this->assertSame(0, Category::whereNull('user_id')->count());
    }

    public function test_index_only_lists_the_users_own_categories(): void
    {
        $alice = User::factory()->create();
        User::factory()->create();

        $this->actingAs($alice, 'sanctum')
            ->getJson('/api/v1/categories')
            ->assertOk()
            ->assertJsonCount($this->defaultsCount());
    }

    public function test_renaming_a_category_does_not_affect_other_users(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->actingAs($alice, 'sanctum')
            ->putJson('/api/v1/categories/'.$this->cat($alice, 'loisirs')->id, ['name' => 'Sorties'])
            ->assertOk();

        $this->assertSame('Sorties', $this->cat($alice, 'loisirs')->name);
        $this->assertSame('Loisirs', $this->cat($bob, 'loisirs')->name);
    }

    public function test_unused_category_can_be_deleted(): void
    {
        $alice = User::factory()->create();
        $id = $this->cat($alice, 'education')->id;

        $this->actingAs($alice, 'sanctum')->deleteJson("/api/v1/categories/{$id}")->assertNoContent();

        $this->assertNull(Category::find($id));
    }

    public function test_used_category_requires_a_reassignment_target(): void
    {
        $alice = User::factory()->create();
        $account = Account::create(['user_id' => $alice->id, 'name' => 'C', 'type' => 'bank', 'balance' => 100, 'currency_code' => 'EUR']);
        $source = $this->cat($alice, 'shopping');
        $target = $this->cat($alice, 'autre');

        $expense = Expense::create([
            'user_id' => $alice->id, 'account_id' => $account->id, 'category_id' => $source->id,
            'title' => 'Achat', 'amount' => 20, 'currency_code' => 'EUR', 'date' => '2026-03-02', 'status' => 'completed',
        ]);
        $budget = Budget::create(['user_id' => $alice->id, 'month' => 3, 'year' => 2026, 'total_budget' => 500]);
        BudgetCategory::create(['budget_id' => $budget->id, 'category_id' => $source->id, 'allocated_amount' => 100, 'spent_amount' => 20]);
        BudgetCategory::create(['budget_id' => $budget->id, 'category_id' => $target->id, 'allocated_amount' => 50, 'spent_amount' => 5]);

        $this->actingAs($alice, 'sanctum')
            ->deleteJson("/api/v1/categories/{$source->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reassign_to');

        // Une catégorie de revenus n'est pas une cible valide pour des dépenses.
        $this->actingAs($alice, 'sanctum')
            ->deleteJson("/api/v1/categories/{$source->id}", ['reassign_to' => $this->cat($alice, 'salaire', 'income')->id])
            ->assertUnprocessable();

        $this->actingAs($alice, 'sanctum')
            ->deleteJson("/api/v1/categories/{$source->id}", ['reassign_to' => $target->id])
            ->assertNoContent();

        $this->assertSame($target->id, $expense->fresh()->category_id);
        $line = BudgetCategory::where('budget_id', $budget->id)->sole();
        $this->assertSame($target->id, $line->category_id);
        $this->assertEqualsWithDelta(150, (float) $line->allocated_amount, 0.001);
        $this->assertEqualsWithDelta(25, (float) $line->spent_amount, 0.001);
    }

    public function test_duplicate_name_is_refused_per_type(): void
    {
        $alice = User::factory()->create();

        $this->actingAs($alice, 'sanctum')
            ->postJson('/api/v1/categories', ['name' => 'Transport', 'type' => 'expense'])
            ->assertUnprocessable();

        // Même nom, autre type : autorisé.
        $this->actingAs($alice, 'sanctum')
            ->postJson('/api/v1/categories', ['name' => 'Transport', 'type' => 'income'])
            ->assertCreated();
    }

    public function test_restore_defaults_recreates_only_deleted_categories(): void
    {
        $alice = User::factory()->create();
        $this->cat($alice, 'education')->delete();
        $this->cat($alice, 'cadeau', 'income')->delete();

        $this->actingAs($alice, 'sanctum')
            ->postJson('/api/v1/categories/restore-defaults')
            ->assertOk()
            ->assertJsonPath('created', 2);

        $this->assertSame($this->defaultsCount(), Category::where('user_id', $alice->id)->count());
    }

    public function test_expense_cannot_use_another_users_category(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $account = Account::create(['user_id' => $alice->id, 'name' => 'C', 'type' => 'bank', 'balance' => 100, 'currency_code' => 'EUR']);

        $this->actingAs($alice, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'title' => 'X', 'amount' => 5, 'date' => '2026-03-01', 'account_id' => $account->id,
                'category_id' => $this->cat($bob, 'transport')->id, 'currency_code' => 'EUR',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category_id');
    }
}
