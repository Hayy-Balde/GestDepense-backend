<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AvatarUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_uses_the_configured_disk_and_replaces_the_previous_file(): void
    {
        config(['filesystems.avatar_disk' => 's3']);
        Storage::fake('s3');
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/auth/avatar', ['avatar' => UploadedFile::fake()->image('a.png')])
            ->assertOk();

        $files = Storage::disk('s3')->files('avatars');
        $this->assertCount(1, $files);
        $first = $files[0];

        $this->actingAs($user->fresh(), 'sanctum')
            ->post('/api/v1/auth/avatar', ['avatar' => UploadedFile::fake()->image('b.png')])
            ->assertOk();

        // L'ancien fichier est supprimé, seul le nouveau subsiste.
        Storage::disk('s3')->assertMissing($first);
        $this->assertCount(1, Storage::disk('s3')->files('avatars'));
    }

    public function test_external_google_avatar_is_never_deleted(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['avatar' => 'https://lh3.googleusercontent.com/a/photo.jpg']);

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/auth/avatar', ['avatar' => UploadedFile::fake()->image('a.png')])
            ->assertOk();

        $this->assertStringNotContainsString('googleusercontent', $user->fresh()->avatar);
        $this->assertCount(1, Storage::disk('public')->files('avatars'));
    }
}
