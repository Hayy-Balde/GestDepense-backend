<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class SocialAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_oauth_redirect_generates_a_server_side_state(): void
    {
        $state = null;

        Socialite::shouldReceive('driver')->once()->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->once()->andReturnSelf();
        Socialite::shouldReceive('with')
            ->once()
            ->with(Mockery::on(function (array $parameters) use (&$state): bool {
                $state = $parameters['state'] ?? null;

                return is_string($state) && strlen($state) === 64;
            }))
            ->andReturnSelf();
        Socialite::shouldReceive('redirect')
            ->once()
            ->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth'));

        $this->get('/api/auth/google/redirect')
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth')
            ->assertCookie('oauth_state_google', $state, false);

        $this->assertSame(
            ['provider' => 'google', 'code_challenge' => null],
            Cache::get('oauth_state:'.$state),
        );
    }

    public function test_oauth_callback_rejects_an_unknown_or_replayed_state(): void
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        $this->withUnencryptedCookie('oauth_state_google', 'inconnu')
            ->get('/api/auth/google/callback?state=inconnu')
            ->assertRedirect($frontend.'/auth/callback?error=invalid_state');

        Cache::put('oauth_state:rejoue', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-replay',
            'email' => 'replay@example.com',
            'email_verified' => true,
        ]);

        $this->withUnencryptedCookie('oauth_state_google', 'rejoue')
            ->get('/api/auth/google/callback?state=rejoue')
            ->assertRedirect();

        $this->withUnencryptedCookie('oauth_state_google', 'rejoue')
            ->get('/api/auth/google/callback?state=rejoue')
            ->assertRedirect($frontend.'/auth/callback?error=invalid_state');
    }

    public function test_oauth_callback_rejects_an_unverified_provider_email(): void
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        Cache::put('oauth_state:non-verifie', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-unverified',
            'email' => 'unverified@example.com',
            'email_verified' => false,
        ]);

        $this->withUnencryptedCookie('oauth_state_google', 'non-verifie')
            ->get('/api/auth/google/callback?state=non-verifie')
            ->assertRedirect($frontend.'/auth/callback?error=email_unverified');

        $this->assertDatabaseMissing('users', ['email' => 'unverified@example.com']);
    }

    public function test_oauth_callback_rejects_a_missing_email(): void
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        Cache::put('oauth_state:sans-email', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-no-email',
            'email' => null,
            'email_verified' => true,
        ]);

        $this->withUnencryptedCookie('oauth_state_google', 'sans-email')
            ->get('/api/auth/google/callback?state=sans-email')
            ->assertRedirect($frontend.'/auth/callback?error=email_missing');
    }

    public function test_oauth_callback_creates_a_verified_user_and_issues_a_one_time_code(): void
    {
        Cache::put('oauth_state:nouveau', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-new',
            'name' => 'Nouvel Utilisateur',
            'email' => 'oauth-new@example.com',
            'avatar' => 'https://example.com/avatar.png',
            'email_verified' => true,
        ]);

        $response = $this->withUnencryptedCookie('oauth_state_google', 'nouveau')
            ->get('/api/auth/google/callback?state=nouveau')
            ->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('/auth/callback?code=', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;

        $this->assertIsString($code);

        $user = User::where('email', 'oauth-new@example.com')->firstOrFail();

        $this->assertSame('google-new', $user->google_id);
        $this->assertNotNull($user->email_verified_at);

        $this->postJson('/api/auth/oauth/exchange', ['code' => $code])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'user']);
    }

    public function test_oauth_callback_links_an_existing_verified_password_account(): void
    {
        $user = User::factory()->create([
            'email' => 'link@example.com',
            'google_id' => null,
        ]);

        Cache::put('oauth_state:liaison', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-link',
            'email' => 'link@example.com',
            'email_verified' => true,
        ]);

        $this->withUnencryptedCookie('oauth_state_google', 'liaison')
            ->get('/api/auth/google/callback?state=liaison')
            ->assertRedirect();

        $user->refresh();

        $this->assertSame('google-link', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_oauth_callback_refuses_to_link_an_unverified_password_account(): void
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        $user = User::factory()->unverified()->create([
            'email' => 'unverified-link@example.com',
            'google_id' => null,
        ]);

        Cache::put('oauth_state:liaison-refusee', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-attacker',
            'email' => 'unverified-link@example.com',
            'email_verified' => true,
        ]);

        $this->withUnencryptedCookie('oauth_state_google', 'liaison-refusee')
            ->get('/api/auth/google/callback?state=liaison-refusee')
            ->assertRedirect($frontend.'/auth/callback?error=account_link_required');

        $this->assertNull($user->fresh()->google_id);
    }

    public function test_oauth_callback_marks_an_existing_linked_account_as_verified(): void
    {
        $user = User::factory()->create([
            'email' => 'deja-lie@example.com',
            'google_id' => 'google-linked',
            'email_verified_at' => null,
        ]);

        Cache::put('oauth_state:deja-lie', 'google', 300);
        $this->mockGoogleUser([
            'id' => 'google-linked',
            'email' => 'deja-lie@example.com',
            'email_verified' => true,
        ]);

        $this->withUnencryptedCookie('oauth_state_google', 'deja-lie')
            ->get('/api/auth/google/callback?state=deja-lie')
            ->assertRedirect();

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    private function mockGoogleUser(array $attributes): void
    {
        $socialUser = SocialiteUser::fake($attributes);

        Socialite::shouldReceive('driver')->once()->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->once()->andReturnSelf();
        Socialite::shouldReceive('user')->once()->andReturn($socialUser);
    }
}
