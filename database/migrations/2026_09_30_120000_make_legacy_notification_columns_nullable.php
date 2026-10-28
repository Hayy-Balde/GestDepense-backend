<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rend `user_id`, `title` et `body` nullables sur `notifications`.
 *
 * La table a d'abord été créée sur un modèle maison, avec ces trois colonnes en
 * `NOT NULL`. La migration `2026_08_03_000000_add_notifiable_to_notifications_table`
 * est ensuite venue greffer le système de notifications natif de Laravel
 * (`notifiable_type` / `notifiable_id`) sans assouplir les colonnes d'origine.
 *
 * Les deux schémas n'ont jamais été cohérents ensemble : `DatabaseNotification`
 * n'écrit que `id`, `type`, `data`, `read_at`, `notifiable_*`. Concrètement,
 * *tout* appel à `$user->notify(...)` sur le canal `database` échouait sur
 * `NOT NULL constraint failed: notifications.user_id` — donc les alertes de
 * budget dépassé et les rappels d'abonnement n'arrivaient jamais.
 *
 * Aucune ligne existante n'est modifiée : les colonnes conservent leurs valeurs
 * lorsqu'elles sont présentes, et restent simplement facultatives.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Chaque colonne est redéclarée avec son type d'origine : `change()`
        // régénère la définition complète, et un `string()` sur `user_id`
        // convertirait le `uuid` en `varchar`, ce que PostgreSQL refuse tant
        // que la clé étrangère est en place.
        Schema::table('notifications', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
            $table->string('title')->nullable()->change();
            $table->text('body')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rétrograder exigerait de savoir quoi mettre dans les colonnes des
        // lignes créées depuis : le contenu pertinent est dans `data`, pas ici.
        // La migration est donc volontairement irréversible.
    }
};
