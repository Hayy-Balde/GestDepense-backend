<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Helpers\UserAgentParser;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Espace d'administration (routes protégées par le middleware `admin`).
 */
class AdminController extends Controller
{
    public function overview(AdminStatsService $stats): JsonResponse
    {
        return response()->json($stats->overview());
    }

    /**
     * Comptes de la plateforme avec leur activité, sans le détail de leurs
     * opérations.
     */
    public function users(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'sort' => 'nullable|in:created_at,last_active_at,operations,name',
            'direction' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $lastToken = DB::table('personal_access_tokens')
            ->selectRaw('max(coalesce(last_used_at, created_at))')
            ->whereColumn('tokenable_id', 'users.id')
            ->where('tokenable_type', User::class);

        $query = User::query()
            ->select('users.*')
            ->selectSub($lastToken, 'last_active_at')
            ->selectSub(DB::table('expenses')->selectRaw('count(*)')->whereColumn('user_id', 'users.id'), 'expenses_count')
            ->selectSub(DB::table('incomes')->selectRaw('count(*)')->whereColumn('user_id', 'users.id'), 'incomes_count')
            ->selectSub(DB::table('accounts')->selectRaw('count(*)')->whereColumn('user_id', 'users.id'), 'accounts_count');

        if (! empty($validated['search'])) {
            $term = '%'.mb_strtolower($validated['search']).'%';
            $query->where(fn ($q) => $q->whereRaw('lower(users.name) like ?', [$term])->orWhereRaw('lower(users.email) like ?', [$term]));
        }

        $direction = $validated['direction'] ?? 'desc';
        match ($validated['sort'] ?? 'created_at') {
            'last_active_at' => $query->orderByRaw('last_active_at '.($direction === 'asc' ? 'asc' : 'desc').' nulls last'),
            'operations' => $query->orderByRaw('(expenses_count + incomes_count) '.$direction),
            'name' => $query->orderBy('users.name', $direction),
            default => $query->orderBy('users.created_at', $direction),
        };

        $page = $query->paginate((int) ($validated['per_page'] ?? 25));

        $userIds = collect($page->items())->pluck('id');
        $agents = DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $userIds)
            ->orderByRaw('coalesce(last_used_at, created_at) desc')
            ->get(['tokenable_id', 'user_agent'])
            ->groupBy('tokenable_id');

        $page->through(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar,
            'created_at' => $user->created_at?->toIso8601String(),
            'last_active_at' => $user->getAttribute('last_active_at'),
            'email_verified' => $user->email_verified_at !== null,
            'onboarded' => $user->onboarded_at !== null,
            'two_factor' => $user->two_factor_confirmed_at !== null,
            'google' => $user->google_id !== null,
            'is_admin' => $user->isAdmin(),
            'currency_code' => $user->currency_code,
            'platforms' => ($agents->get($user->id) ?? collect())
                ->map(fn ($t) => UserAgentParser::platform($t->user_agent))
                ->unique()
                ->values(),
            'expenses_count' => (int) $user->getAttribute('expenses_count'),
            'incomes_count' => (int) $user->getAttribute('incomes_count'),
            'accounts_count' => (int) $user->getAttribute('accounts_count'),
        ]);

        return response()->json($page);
    }
}
