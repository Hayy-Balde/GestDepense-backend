<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Currency;
use App\Models\User;
use App\Services\CurrencyConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use OTPHP\TOTP;
use Tests\TestCase;

/**
 * Non-régressions du lot P0 : ré-authentification, chiffrement 2FA, validation
 * du profil et absence de parité implicite entre devises.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_an_account_requires_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'Password123!']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/v1/auth/account')
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/v1/auth/account', ['password' => 'mauvais-mot-de-passe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/v1/auth/account', ['password' => 'Password123!'])
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_enabling_two_factor_requires_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'Password123!']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/enable')
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/enable', ['password' => 'mauvais-mot-de-passe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/enable', ['password' => 'Password123!'])
            ->assertOk()
            ->assertJsonStructure(['secret', 'qr_code_uri']);

        $secret = $response->json('secret');
        $raw = DB::table('users')->where('id', $user->id)->value('two_factor_secret');

        // Le secret doit être chiffré au repos mais rester lisible via le cast.
        $this->assertNotSame($secret, $raw);
        $this->assertSame($secret, $user->fresh()->two_factor_secret);
    }

    public function test_disabling_two_factor_requires_password_and_a_valid_code(): void
    {
        $user = User::factory()->create(['password' => 'Password123!']);
        $token = $user->createToken('test')->plainTextToken;

        $secret = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/enable', ['password' => 'Password123!'])
            ->assertOk()
            ->json('secret');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/disable', ['code' => TOTP::create($secret)->now()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/disable', [
                'password' => 'mauvais-mot-de-passe',
                'code' => TOTP::create($secret)->now(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/disable', [
                'password' => 'Password123!',
                'code' => '000000',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/2fa/disable', [
                'password' => 'Password123!',
                'code' => TOTP::create($secret)->now(),
            ])
            ->assertOk();

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_profile_update_validates_currency_and_preferences(): void
    {
        Currency::create(['code' => 'USD', 'name' => 'Dollar US', 'symbol' => '$', 'decimal_places' => 2]);
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/auth/user', ['currency_code' => 'TOOLONG'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('currency_code');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/auth/user', [
                'currency_code' => 'USD',
                'preferences' => ['theme' => 'dark'],
            ])
            ->assertOk();

        $user->refresh();

        $this->assertSame('USD', $user->currency_code);
        $this->assertSame('dark', $user->preferences['theme']);
    }

    public function test_currency_conversion_refuses_to_assume_parity(): void
    {
        $converter = app(CurrencyConverter::class);

        $this->assertSame(10.0, $converter->convert(10, 'EUR', 'EUR'));

        $this->expectException(BusinessException::class);

        $converter->convert(10, 'EUR', 'GNF');
    }
}
