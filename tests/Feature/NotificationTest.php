<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

/**
 * La liste des notifications est bornée, mais le compteur de non-lues ne doit
 * pas l'être : sinon le badge de l'en-tête ment dès qu'un utilisateur a plus de
 * notifications non lues que la page renvoyée.
 */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private function seedNotifications(User $user, int $total): void
    {
        for ($i = 0; $i < $total; $i++) {
            $user->notify(new FakeNotification);
        }
    }

    private function markLatestRead(User $user, int $count): void
    {
        $user->notifications()->latest()->take($count)->get()->each->markAsRead();
    }

    public function test_liste_bornee_au_limite_demandee(): void
    {
        $user = User::factory()->create();
        $this->seedNotifications($user, 30);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notifications?limit=5');

        $response->assertOk();
        $this->assertCount(5, $response->json('data'));
    }

    public function test_compteur_indique_le_total_reel_non_borne(): void
    {
        $user = User::factory()->create();
        $this->seedNotifications($user, 30);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notifications?limit=5');

        $response->assertOk();
        // 30 non lues, page de 5 : le badge doit dire 30, pas 5.
        $this->assertSame(30, $response->json('unread_count'));
    }

    public function test_compteur_exclut_les_notifications_deja_lues(): void
    {
        $user = User::factory()->create();
        $this->seedNotifications($user, 10);
        $this->markLatestRead($user, 4);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notifications');

        $response->assertOk();
        $this->assertSame(6, $response->json('unread_count'));
    }

    public function test_limite_plafonnee_a_cent(): void
    {
        $user = User::factory()->create();
        $this->seedNotifications($user, 120);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notifications?limit=100000');

        $response->assertOk();
        $this->assertLessThanOrEqual(100, count($response->json('data')));
    }
}

/** Notification minimale : seuls `via` et le canal base de données sont utiles ici. */
class FakeNotification extends Notification
{
    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['message' => 'Notification de test'];
    }
}
