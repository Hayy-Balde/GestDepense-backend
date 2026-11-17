<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BudgetCategory;
use App\Models\Category;
use App\Models\Expense;
use App\Models\Income;
use App\Support\DefaultCategories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

/**
 * Catégories de l'utilisateur.
 *
 * Chaque compte possède ses propres catégories (créées à l'inscription) et
 * peut les renommer, les supprimer ou en ajouter librement.
 */
class CategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $categories = Category::where('user_id', $request->user()->id)
            ->withCount(['expenses', 'incomes'])
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json($categories);
    }

    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueName($userId, $request->input('type'))],
            'type' => 'required|in:expense,income',
            'color' => 'nullable|string|max:20',
            'icon' => 'nullable|string|max:50',
            'sort_order' => 'nullable|integer',
        ]);

        $validated['user_id'] = $userId;
        $validated['slug'] = Str::slug($validated['name']);
        $validated['sort_order'] ??= (int) Category::where('user_id', $userId)
            ->where('type', $validated['type'])
            ->max('sort_order') + 1;

        $category = Category::create($validated);

        return response()->json($category, 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json($this->owned($request, $id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $category = $this->owned($request, $id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', $this->uniqueName($category->user_id, $category->type->value, $category->id)],
            'color' => 'nullable|string|max:20',
            'icon' => 'nullable|string|max:50',
            'sort_order' => 'nullable|integer',
        ]);

        // Le type n'est pas modifiable : des dépenses rangées dans une
        // catégorie de revenus fausseraient tous les totaux.
        $category->update($validated);

        return response()->json($category);
    }

    /**
     * Supprime une catégorie. Si des opérations l'utilisent, `reassign_to`
     * (une autre catégorie du même type) est obligatoire : les dépenses,
     * revenus et lignes de budget y sont déplacés avant la suppression.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $category = $this->owned($request, $id);
        $userId = $request->user()->id;

        $usage = Expense::where('category_id', $category->id)->count()
            + Income::where('category_id', $category->id)->count();

        $validated = $request->validate([
            'reassign_to' => [
                $usage > 0 ? 'required' : 'nullable',
                'uuid',
                'different:id',
                Rule::exists('categories', 'id')
                    ->where('user_id', $userId)
                    ->where('type', $category->type->value),
            ],
        ], [
            'reassign_to.required' => "Cette catégorie est utilisée par {$usage} opération(s) : choisissez la catégorie qui les recevra.",
        ]);

        $target = $validated['reassign_to'] ?? null;

        if ($target === $category->id) {
            throw ValidationException::withMessages([
                'reassign_to' => ['Choisissez une autre catégorie.'],
            ]);
        }

        DB::transaction(function () use ($category, $target): void {
            if ($target) {
                Expense::where('category_id', $category->id)->update(['category_id' => $target]);
                Income::where('category_id', $category->id)->update(['category_id' => $target]);

                // Une ligne de budget existe peut-être déjà pour la cible :
                // on fusionne les montants plutôt que de violer l'unicité.
                foreach (BudgetCategory::where('category_id', $category->id)->get() as $line) {
                    $existing = BudgetCategory::where('budget_id', $line->budget_id)
                        ->where('category_id', $target)
                        ->first();

                    if ($existing) {
                        $existing->update([
                            'allocated_amount' => (float) $existing->allocated_amount + (float) $line->allocated_amount,
                            'spent_amount' => (float) $existing->spent_amount + (float) $line->spent_amount,
                        ]);
                        $line->delete();
                    } else {
                        $line->update(['category_id' => $target]);
                    }
                }
            }

            $category->delete();
        });

        return response()->json(null, 204);
    }

    /**
     * Recrée les catégories par défaut supprimées (sans toucher aux autres).
     */
    public function restoreDefaults(Request $request): JsonResponse
    {
        $created = DefaultCategories::provisionFor($request->user());

        return response()->json([
            'created' => $created,
            'categories' => Category::where('user_id', $request->user()->id)
                ->orderBy('type')->orderBy('sort_order')->get(),
        ]);
    }

    private function owned(Request $request, string $id): Category
    {
        return Category::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function uniqueName(string $userId, ?string $type, ?string $ignoreId = null): Unique
    {
        $rule = Rule::unique('categories', 'name')
            ->where('user_id', $userId)
            ->where('type', $type ?? '');

        return $ignoreId ? $rule->ignore($ignoreId) : $rule;
    }
}
