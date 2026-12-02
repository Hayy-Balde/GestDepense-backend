<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\OAuthHandoffService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/**
 * Connexion Google depuis l'application Android.
 *
 * Le code de passerelle revient par le lien profond `fintrack://`, qu'une
 * autre application pourrait déclarer. Il est donc lié à un défi PKCE : sans
 * le vérificateur d'origine, il ne doit pas pouvoir être échangé.
 * Le même parcours sert à l'application macOS (`platform=desktop`).
 */
class MobileOAuthPkceTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private function issueMobileCode(User $user): string
    {
        $challenge = OAuthHandoffService::challengeFor(self::VERIFIER);

        return app(OAuthHandoffService::class)->issue($user, $challenge);
    }

    public function test_challenge_matches_rfc7636_example(): void
    {
        $this->assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            OAuthHandoffService::challengeFor(self::VERIFIER),
        );
    }

    public function test_mobile_code_is_exchanged_with_the_right_verifier(): void
    {
        $code = $this->issueMobileCode(User::factory()->create());

        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'code_verifier' => self::VERIFIER,
        ])->assertOk()->assertJsonStructure(['access_token', 'user']);
    }

    public function test_intercepted_mobile_code_without_verifier_is_rejected(): void
    {
        $code = $this->issueMobileCode(User::factory()->create());

        $this->postJson('/api/auth/oauth/exchange', ['code' => $code])->assertStatus(401);
    }

    public function test_mobile_code_with_wrong_verifier_is_rejected_and_consumed(): void
    {
        $code = $this->issueMobileCode(User::factory()->create());

        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'code_verifier' => str_repeat('a', 43),
        ])->assertStatus(401);

        // Une tentative ratée consomme le code : il ne peut plus servir.
        $this->postJson('/api/auth/oauth/exchange', [
            'code' => $code,
            'code_verifier' => self::VERIFIER,
        ])->assertStatus(401);
    }

    public function test_web_code_still_works_without_verifier(): void
    {
        $code = app(OAuthHandoffService::class)->issue(User::factory()->create());

        $this->postJson('/api/auth/oauth/exchange', ['code' => $code])->assertOk();
    }

    public function test_android_redirect_requires_a_valid_challenge(): void
    {
        $this->get('/api/auth/google/redirect?platform=android&code_challenge=trop-court')
            ->assertStatus(422);
    }

    public function test_native_login_returns_to_the_deep_link_with_a_pkce_bound_code(): void
    {
        $challenge = OAuthHandoffService::challengeFor(self::VERIFIER);

        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('with')->andReturnSelf();
        Socialite::shouldReceive('redirect')->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth'));

        $redirect = $this->get('/api/auth/google/redirect?platform=desktop&code_challenge='.$challenge)
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth');

        $state = $redirect->getCookie('oauth_state_google', false)?->getValue();
        $this->assertIsString($state);
        $this->assertSame(['provider' => 'google', 'code_challenge' => $challenge], Cache::get('oauth_state:'.$state));

        Socialite::shouldReceive('user')->andReturn(SocialiteUser::fake([
            'id' => 'google-native',
            'name' => 'Natif',
            'email' => 'native@example.com',
            'email_verified' => true,
        ]));

        $location = (string) $this->withUnencryptedCookie('oauth_state_google', $state)
            ->get('/api/auth/google/callback?state='.$state)
            ->headers->get('Location');

        $this->assertStringStartsWith('fintrack://auth/callback?code=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->postJson('/api/auth/oauth/exchange', ['code' => $query['code']])->assertStatus(401);
    }
}
