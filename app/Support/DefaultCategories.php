<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catégories créées pour chaque nouvel utilisateur.
 *
 * Chaque utilisateur possède ses propres catégories : il peut les renommer ou
 * les supprimer sans affecter les autres comptes. Le `slug` conserve la clé
 * d'origine pour retrouver une catégorie par défaut (ex. « factures »).
 */
final class DefaultCategories
{
    /** @var array<string, array<string, array{name: string, icon: string, color: string}>> */
    public const LIST = [
        'expense' => [
            'alimentation' => ['name' => 'Alimentation', 'icon' => 'utensils', 'color' => '#F97316'],
            'transport' => ['name' => 'Transport', 'icon' => 'car', 'color' => '#3B82F6'],
            'logement' => ['name' => 'Logement', 'icon' => 'home', 'color' => '#8B5CF6'],
            'sante' => ['name' => 'Santé', 'icon' => 'heart', 'color' => '#EF4444'],
            'education' => ['name' => 'Éducation', 'icon' => 'graduation-cap', 'color' => '#06B6D4'],
            'loisirs' => ['name' => 'Loisirs', 'icon' => 'gamepad-2', 'color' => '#EC4899'],
            'shopping' => ['name' => 'Shopping', 'icon' => 'shopping-bag', 'color' => '#A855F7'],
            'factures' => ['name' => 'Factures', 'icon' => 'receipt', 'color' => '#F59E0B'],
            'famille' => ['name' => 'Famille', 'icon' => 'users', 'color' => '#10B981'],
            'autre' => ['name' => 'Autre', 'icon' => 'more-horizontal', 'color' => '#6B7280'],
        ],
        'income' => [
            'salaire' => ['name' => 'Salaire', 'icon' => 'briefcase', 'color' => '#16A34A'],
            'business' => ['name' => 'Business', 'icon' => 'building-2', 'color' => '#4F46E5'],
            'freelance' => ['name' => 'Freelance', 'icon' => 'laptop', 'color' => '#0EA5E9'],
            'investissement' => ['name' => 'Investissement', 'icon' => 'trending-up', 'color' => '#8B5CF6'],
            'cadeau' => ['name' => 'Cadeau', 'icon' => 'gift', 'color' => '#EC4899'],
            'autre' => ['name' => 'Autre', 'icon' => 'more-horizontal', 'color' => '#6B7280'],
        ],
    ];

    /**
     * Crée les catégories par défaut manquantes de l'utilisateur.
     * Idempotent : une catégorie dont le slug existe déjà n'est pas recréée.
     *
     * @return int nombre de catégories créées
     */
    public static function provisionFor(User $user): int
    {
        $existing = Category::where('user_id', $user->id)
            ->whereNotNull('slug')
            ->get(['type', 'slug'])
            ->map(fn (Category $c): string => $c->type->value.':'.$c->slug)
            ->flip();

        $now = now();
        $rows = [];

        foreach (self::LIST as $type => $categories) {
            $order = 0;

            foreach ($categories as $slug => $category) {
                if (! isset($existing["{$type}:{$slug}"])) {
                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'user_id' => $user->id,
                        'type' => $type,
                        'slug' => $slug,
                        'name' => $category['name'],
                        'icon' => $category['icon'],
                        'color' => $category['color'],
                        'sort_order' => $order,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $order++;
            }
        }

        if ($rows !== []) {
            DB::table('categories')->insert($rows);
        }

        return count($rows);
    }
}
