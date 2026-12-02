<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Helpers\UserAgentParser;
use App\Models\Account;
use App\Models\Category;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function expenseFor(User $user, int $count = 1): void
    {
        $account = Account::create([
            'user_id' => $user->id,
            'name' => 'Compte',
            'type' => 'bank',
            'balance' => 1000,
            'currency_code' => 'EUR',
        ]);
        $category = Category::create(['user_id' => $user->id, 'name' => 'Courses', 'type' => 'expense']);

        foreach (range(1, $count) as $n) {
            Expense::create([
                'user_id' => $user->id,
                'account_id' => $account->id,
                'category_id' => $category->id,
                'amount' => 10,
                'title' => 'Achat '.Str::random(4),
                'date' => now()->toDateString(),
                'currency_code' => 'EUR',
            ]);
        }
    }

    public function test_a_regular_user_cannot_open_the_admin_area(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/overview')->assertForbidden();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/users')->assertForbidden();
    }

    public function test_the_overview_counts_users_and_feature_usage(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $alice = User::factory()->create(['two_factor_confirmed_at' => now()]);
        User::factory()->unverified()->create();

        $this->expenseFor($alice, 3);
        $this->expenseFor($admin, 1);

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/overview')->assertOk();

        $response->assertJsonPath('users.total', 3)
            ->assertJsonPath('users.verified', 2)
            ->assertJsonPath('users.two_factor', 1)
            ->assertJsonPath('users.admins', 1)
            ->assertJsonPath('users.with_operations', 2)
            ->assertJsonPath('users.without_operations', 1)
            ->assertJsonPath('users.new.month', 3)
            ->assertJsonPath('users.active.week', 2);

        $expenses = collect($response->json('features'))->firstWhere('key', 'expenses');
        $this->assertSame(4, $expenses['total']);
        $this->assertSame(2, $expenses['users']);

        $this->assertSame('Courses', $response->json('top_categories.0.name'));
        $this->assertSame(4, $response->json('top_categories.0.operations'));
        $this->assertSame(40.0, (float) $response->json('currencies.expenses.0.amount'));
        $this->assertCount(30, $response->json('activity'));
        $this->assertSame(4, collect($response->json('activity'))->sum('expenses'));
        $this->assertCount(12, $response->json('signups.monthly'));
        $this->assertSame(3, collect($response->json('signups.monthly'))->last()['total']);
    }

    public function test_the_user_list_shows_activity_without_financial_details(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $bob = User::factory()->create(['name' => 'Bob Martin']);
        $this->expenseFor($bob, 2);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/users?search=bob')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Bob Martin')
            ->assertJsonPath('data.0.expenses_count', 2)
            ->assertJsonPath('data.0.accounts_count', 1)
            ->assertJsonPath('data.0.is_admin', false);

        $this->assertArrayNotHasKey('password', $response->json('data.0'));
        $this->assertArrayNotHasKey('balance', $response->json('data.0'));

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/users?sort=operations')->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/users?sort=last_active_at')->assertOk();
    }

    public function test_admin_emails_promote_only_verified_accounts(): void
    {
        config(['auth.admin_emails' => ['boss@example.com']]);

        $boss = User::factory()->create(['email' => 'Boss@example.com']);
        $impostor = User::factory()->unverified()->create(['email' => 'boss@example.com.fake']);
        $unverified = User::factory()->unverified()->make(['email' => 'boss@example.com']);

        $this->assertTrue($boss->isAdmin());
        $this->assertFalse($impostor->isAdmin());
        $this->assertFalse($unverified->isAdmin());

        $this->actingAs($boss, 'sanctum')->getJson('/api/v1/auth/user')->assertJsonPath('is_admin', true)->assertJsonMissingPath('role');
        $this->actingAs($boss, 'sanctum')->getJson('/api/v1/admin/overview')->assertOk();
    }

    public function test_the_grant_command_toggles_the_role(): void
    {
        $user = User::factory()->create(['email' => 'chef@example.com']);

        $this->artisan('admin:grant', ['email' => 'CHEF@example.com'])->assertSuccessful();
        $this->assertTrue($user->fresh()->isAdmin());

        $this->artisan('admin:grant', ['email' => 'chef@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->isAdmin());

        $this->artisan('admin:grant', ['email' => 'inconnu@example.com'])->assertFailed();
    }

    public function test_platforms_are_recognised_from_the_user_agent(): void
    {
        $this->assertSame('android', UserAgentParser::platform('Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/AP1A; wv) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'));
        $this->assertSame('desktop', UserAgentParser::platform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Fin-Track/1.2.0 Chrome/142.0 Electron/39.8.10 Safari/537.36'));
        $this->assertSame('web_mobile', UserAgentParser::platform('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 Safari/604.1'));
        $this->assertSame('web', UserAgentParser::platform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.0 Safari/605.1.15'));
        $this->assertSame('unknown', UserAgentParser::platform(null));
    }
}
