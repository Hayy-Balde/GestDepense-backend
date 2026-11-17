<?php

use App\Models\User;
use App\Support\DefaultCategories;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Catégories propres à chaque utilisateur.
 *
 * Les catégories « système » (user_id NULL) étaient partagées par tous les
 * comptes : personne ne pouvait les renommer ni les supprimer. Chaque
 * utilisateur reçoit désormais sa propre copie ; les dépenses, revenus et
 * lignes de budget qui pointaient vers une catégorie système sont rattachés à
 * la copie de leur propriétaire, puis les catégories système sont supprimées.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $system = DB::table('categories')->whereNull('user_id')->get();
            $now = now();

            foreach (DB::table('users')->pluck('id') as $userId) {
                $map = [];

                foreach ($system as $category) {
                    // Une catégorie personnelle de même slug et type existe
                    // déjà : on la réutilise plutôt que de créer un doublon.
                    $existing = $category->slug === null ? null : DB::table('categories')
                        ->where('user_id', $userId)
                        ->where('type', $category->type)
                        ->where('slug', $category->slug)
                        ->value('id');

                    if ($existing === null) {
                        $existing = (string) Str::uuid();
                        DB::table('categories')->insert([
                            'id' => $existing,
                            'user_id' => $userId,
                            'name' => $category->name,
                            'type' => $category->type,
                            'icon' => $category->icon,
                            'color' => $category->color,
                            'slug' => $category->slug,
                            'sort_order' => $category->sort_order,
                            'is_system' => false,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    $map[$category->id] = $existing;
                }

                foreach ($map as $old => $new) {
                    DB::table('expenses')->where('user_id', $userId)->where('category_id', $old)->update(['category_id' => $new]);
                    DB::table('incomes')->where('user_id', $userId)->where('category_id', $old)->update(['category_id' => $new]);
                    DB::table('budget_categories')
                        ->where('category_id', $old)
                        ->whereIn('budget_id', DB::table('budgets')->where('user_id', $userId)->select('id'))
                        ->update(['category_id' => $new]);
                }
            }

            DB::table('categories')->whereNull('user_id')->delete();
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->dropIndex(['is_system', 'slug']);
            $table->dropColumn('is_system');
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->uuid('user_id')->nullable(false)->change();
            $table->index(['user_id', 'type', 'sort_order'], 'categories_user_type_order_index');
        });

        // Les utilisateurs créés sans catégorie système reçoivent les défauts.
        foreach (User::query()->cursor() as $user) {
            DefaultCategories::provisionFor($user);
        }
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropIndex('categories_user_type_order_index');
            $table->uuid('user_id')->nullable()->change();
            $table->boolean('is_system')->default(false);
        });
    }
};
