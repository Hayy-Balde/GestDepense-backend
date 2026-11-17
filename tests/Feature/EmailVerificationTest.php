<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_sends_a_verification_email_and_blocks_business_routes(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Nouveau Compte',
            'email' => 'nouveau@example.com',
            'password' => 'Password123!@#',
            'password_confirmation' => 'Password123!@#',
            'currency_code' => 'EUR',
        ])->assertCreated();

        $user = User::where('email', 'nouveau@example.com')->firstOrFail();

        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailNotification::class);

        $token = $response->json('access_token');

        // Le profil reste lisible pour que le frontend sache rediriger vers la
        // page de vérification, mais les routes métier sont bloquées.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/user')
            ->assertOk()
            ->assertJsonPath('email_verified_at', null);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/accounts')
            ->assertStatus(403)
            ->assertJsonPath('code', 'email_verification_required');
    }

    public function test_registration_is_cancelled_when_the_verification_email_cannot_be_sent(): void
    {
        $this->mock(Factory::class, function ($mock): void {
            $mock->shouldReceive('mailer')->andReturnSelf();
            $mock->shouldReceive('send')->andThrow(new \RuntimeException('SMTP indisponible'));
        });

        $this->postJson('/api/v1/auth/register', [
            'name' => 'SMTP Down',
            'email' => 'smtp-down@example.com',
            'password' => 'Password123!@#',
            'password_confirmation' => 'Password123!@#',
            'currency_code' => 'EUR',
        ])
            ->assertStatus(503)
            ->assertJsonPath('code', 'email_delivery_failed');

        // Le compte est annulé : l'adresse reste disponible pour une nouvelle
        // inscription une fois le service email rétabli.
        $this->assertDatabaseMissing('users', ['email' => 'smtp-down@example.com']);
    }

    public function test_a_signed_link_marks_the_email_as_verified(): void
    {
        $user = User::factory()->unverified()->create([
            'email' => 'verifier@example.com',
        ]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );

        $this->get($url)->assertRedirect(
            rtrim((string) config('app.frontend_url'), '/').'/verifier-email?verified=true'
        );

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_an_unsigned_or_tampered_link_is_rejected(): void
    {
        $user = User::factory()->unverified()->create([
            'email' => 'lien@example.com',
        ]);

        $frontend = rtrim((string) config('app.frontend_url'), '/');

        $this->get('/api/v1/auth/email/verify/'.$user->id.'/'.sha1($user->email))
            ->assertRedirect($frontend.'/verifier-email?error=invalid_signature');

        $tampered = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1('autre-adresse@example.com'),
            ],
        );

        $this->get($tampered)
            ->assertRedirect($frontend.'/verifier-email?error=invalid_link');

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_the_verification_email_contains_a_signed_api_url(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();
        $user->sendEmailVerificationNotification();

        $notification = Notification::sent($user, VerifyEmailNotification::class)->first();
        $this->assertNotNull($notification);

        $mail = $notification->toMail($user);

        $this->assertStringContainsString(
            '/api/v1/auth/email/verify/'.$user->id.'/',
            (string) $mail->actionUrl,
        );
        $this->assertStringContainsString('signature=', (string) $mail->actionUrl);
    }

    public function test_an_unverified_user_can_request_a_new_verification_email(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/email/verification-notification')
            ->assertOk();

        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    public function test_an_already_verified_user_does_not_receive_another_email(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/email/verification-notification')
            ->assertOk();

        Notification::assertNothingSentTo($user);
    }
}
