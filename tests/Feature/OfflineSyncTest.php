<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Expense;
use App\Models\Income;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Écritures différées du mode hors ligne : rejeu sans doublon
 * (Idempotency-Key) et conflits (X-Expected-Updated-At).
 */
class OfflineSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->user = User::factory()->create();
        $this->account = Account::create([
            'user_id' => $this->user->id,
            'name' => 'Compte courant',
            'type' => 'bank',
            'balance' => 1000.00,
            'currency_code' => 'EUR',
        ]);
        $this->category = Category::create([
            'user_id' => $this->user->id,
            'name' => 'Alimentation '.Str::random(5),
            'type' => 'expense',
        ]);
    }

    private function payload(): array
    {
        return [
            'title' => 'Courses hors ligne',
            'amount' => 25.50,
            'date' => now()->toDateString(),
            'category_id' => $this->category->id,
            'account_id' => $this->account->id,
            'currency_code' => 'EUR',
            'payment_method' => 'cash',
        ];
    }

    private function makeExpense(): Expense
    {
        return Expense::create([
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'category_id' => $this->category->id,
            'amount' => 10,
            'title' => 'Courses',
            'date' => now()->toDateString(),
            'currency_code' => 'EUR',
        ]);
    }

    public function test_a_replayed_write_is_created_only_once(): void
    {
        $key = (string) Str::uuid();

        $first = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertCreated();

        $replay = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('expense.id'), $replay->json('expense.id'));
        $this->assertSame(1, Expense::where('title', 'Courses hors ligne')->count());
        // Le solde n'est débité qu'une fois.
        $this->assertEquals(974.50, (float) $this->account->fresh()->balance);
    }

    public function test_a_key_reused_for_another_request_is_refused(): void
    {
        $key = (string) Str::uuid();

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertCreated();

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/expenses', ['amount' => 99] + $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');
    }

    public function test_keys_are_scoped_per_user(): void
    {
        $key = (string) Str::uuid();

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertCreated();

        // Un autre utilisateur ne reçoit jamais la réponse mémorisée du premier.
        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_an_invalid_key_is_rejected(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', 'court')
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertStatus(400);
    }

    public function test_a_stale_offline_update_is_rejected_with_the_current_version(): void
    {
        $expense = $this->makeExpense();
        $seenAt = $expense->updated_at->toIso8601String();

        // Modifiée ailleurs après la saisie hors ligne.
        $this->travel(5)->minutes();
        $expense->update(['title' => 'Modifiée ailleurs']);

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Expected-Updated-At', $seenAt)
            ->putJson("/api/v1/expenses/{$expense->id}", ['title' => 'Saisie hors ligne'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'conflict')
            ->assertJsonPath('current.title', 'Modifiée ailleurs');

        $this->assertSame('Modifiée ailleurs', $expense->fresh()->title);
    }

    public function test_an_up_to_date_offline_update_goes_through(): void
    {
        $expense = $this->makeExpense();

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Expected-Updated-At', $expense->updated_at->toIso8601String())
            ->putJson("/api/v1/expenses/{$expense->id}", ['title' => 'Saisie hors ligne'])
            ->assertOk();

        $this->assertSame('Saisie hors ligne', $expense->fresh()->title);
    }

    public function test_a_stale_offline_delete_is_rejected(): void
    {
        $expense = $this->makeExpense();
        $seenAt = $expense->updated_at->toIso8601String();
        $this->travel(5)->minutes();
        $expense->update(['title' => 'Modifiée ailleurs']);

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Expected-Updated-At', $seenAt)
            ->deleteJson("/api/v1/expenses/{$expense->id}")
            ->assertStatus(409);

        $this->assertNotNull($expense->fresh());
    }

    public function test_an_offline_delete_of_an_already_deleted_line_succeeds(): void
    {
        $expense = $this->makeExpense();
        $seenAt = $expense->updated_at->toIso8601String();
        $expense->delete();

        $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Expected-Updated-At', $seenAt)
            ->deleteJson("/api/v1/expenses/{$expense->id}")
            ->assertOk()
            ->assertJsonPath('code', 'already_deleted');
    }

    public function test_the_conflict_check_never_reveals_another_users_line(): void
    {
        $expense = $this->makeExpense();
        $other = User::factory()->create();

        $this->actingAs($other, 'sanctum')
            ->withHeader('X-Expected-Updated-At', '2000-01-01T00:00:00Z')
            ->putJson("/api/v1/expenses/{$expense->id}", ['title' => 'Intrus'])
            ->assertJsonMissingPath('current');

        $this->assertSame('Courses', $expense->fresh()->title);
    }

    public function test_the_income_history_can_be_downloaded_in_large_pages(): void
    {
        $category = Category::create(['user_id' => $this->user->id, 'name' => 'Salaire '.Str::random(5), 'type' => 'income']);

        foreach (range(1, 20) as $n) {
            Income::create([
                'category_id' => $category->id,
                'user_id' => $this->user->id,
                'account_id' => $this->account->id,
                'title' => "Salaire {$n}",
                'amount' => 100,
                'date' => now()->subDays($n)->toDateString(),
                'currency_code' => 'EUR',
            ]);
        }

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/incomes?per_page=200&start_date='.now()->subYear()->toDateString().'&end_date=2999-12-31')
            ->assertOk()
            ->assertJsonPath('per_page', 200)
            ->assertJsonCount(20, 'data');

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/incomes')
            ->assertJsonPath('per_page', 15);
    }
}
