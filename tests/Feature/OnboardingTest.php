<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_user_needs_onboarding_until_completed(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/user')
            ->assertOk()
            ->assertJsonPath('onboarded_at', null);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/onboarding/complete')
            ->assertOk();

        $this->assertNotNull($user->fresh()->onboarded_at);
        $this->assertFalse($user->fresh()->needsOnboarding());
    }
}
