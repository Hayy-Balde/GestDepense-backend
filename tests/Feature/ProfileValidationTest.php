<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `PUT /auth/user` et `PUT /settings/preferences` n'acceptent que des valeurs
 * exploitables : une devise inconnue ou un fuseau invalide casserait ensuite
 * les conversions et les calculs de dates.
 */
class ProfileValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2]);
    }

    public function test_profile_rejects_unknown_currency_and_invalid_timezone(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/auth/user', ['currency_code' => 'XYZ', 'timezone' => 'Mars/Olympus', 'locale' => '1!'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency_code', 'timezone', 'locale']);
    }

    public function test_profile_accepts_valid_values(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/auth/user', ['currency_code' => 'EUR', 'timezone' => 'Africa/Conakry', 'locale' => 'fr'])
            ->assertOk();

        $this->assertSame('Africa/Conakry', $user->fresh()->timezone);
    }

    public function test_profile_ignores_fields_outside_the_whitelist(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/auth/user', ['email' => 'pirate@example.com', 'role' => 'admin', 'name' => 'Nouveau'])
            ->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('Nouveau', $fresh->name);
        $this->assertNotSame('pirate@example.com', $fresh->email);
    }
}
