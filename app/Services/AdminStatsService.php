<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\UserAgentParser;
use App\Models\Movement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Vue d'ensemble de la plateforme pour l'espace d'administration.
 *
 * Uniquement des agrégats : nombre de comptes, activité et usage des
 * fonctionnalités. Aucune opération individuelle d'un utilisateur n'est
 * exposée. Les regroupements par date se font en PHP pour fonctionner à
 * l'identique sur PostgreSQL (production) et SQLite (tests).
 */
class AdminStatsService
{
    /**
     * Fonctionnalités suivies : table, colonne propriétaire et filtre éventuel.
     *
     * @var array<string, array{label: string, table: string, where?: array<string, mixed>}>
     */
    private const FEATURES = [
        'expenses' => ['label' => 'Dépenses', 'table' => 'expenses'],
        'incomes' => ['label' => 'Revenus', 'table' => 'incomes'],
        'accounts' => ['label' => 'Comptes', 'table' => 'accounts'],
        'caisses' => ['label' => 'Caisses', 'table' => 'caisses'],
        'budgets' => ['label' => 'Budgets', 'table' => 'budgets'],
        'savings' => ['label' => 'Épargnes', 'table' => 'savings'],
        'debts' => ['label' => 'Dettes et prêts', 'table' => 'debts'],
        'subscriptions' => ['label' => 'Abonnements', 'table' => 'subscriptions'],
        'invoices' => ['label' => 'Factures', 'table' => 'invoices'],
        'transfers' => ['label' => 'Transferts', 'table' => 'movements', 'where' => ['type' => Movement::TYPE_TRANSFER]],
        'apports' => ['label' => 'Apports sur compte', 'table' => 'movements', 'where' => ['type' => Movement::TYPE_APPORT]],
        'caisse_funds' => ['label' => 'Alimentations de caisse', 'table' => 'movements', 'where' => ['type' => Movement::TYPE_CAISSE_FUND]],
        'tags' => ['label' => 'Étiquettes', 'table' => 'tags'],
    ];

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $now = CarbonImmutable::now();

        return [
            'generated_at' => $now->toIso8601String(),
            'users' => $this->users($now),
            'signups' => $this->signups($now),
            'activity' => $this->activity($now),
            'platforms' => $this->platforms($now),
            'features' => $this->features($now),
            'top_categories' => $this->topCategories(),
            'currencies' => $this->currencies(),
            'security' => $this->security($now),
        ];
    }

    /** @return array<string, mixed> */
    private function users(CarbonImmutable $now): array
    {
        $total = User::query()->count();
        $withData = $this->usersWithOperations();

        return [
            'total' => $total,
            'verified' => User::query()->whereNotNull('email_verified_at')->count(),
            'onboarded' => User::query()->whereNotNull('onboarded_at')->count(),
            'two_factor' => User::query()->whereNotNull('two_factor_confirmed_at')->count(),
            'google' => User::query()->whereNotNull('google_id')->count(),
            'admins' => User::query()->get(['id', 'role', 'email', 'email_verified_at'])->filter->isAdmin()->count(),
            'with_operations' => $withData,
            'without_operations' => max(0, $total - $withData),
            'new' => [
                'day' => User::query()->where('created_at', '>=', $now->subDay())->count(),
                'week' => User::query()->where('created_at', '>=', $now->subDays(7))->count(),
                'month' => User::query()->where('created_at', '>=', $now->subDays(30))->count(),
            ],
            'active' => [
                'day' => $this->activeUsersSince($now->subDay())->count(),
                'week' => $this->activeUsersSince($now->subDays(7))->count(),
                'month' => $this->activeUsersSince($now->subDays(30))->count(),
            ],
        ];
    }

    /**
     * Comptes actifs depuis `$since` : jeton utilisé, connexion ou opération saisie.
     *
     * @return Collection<int, string>
     */
    public function activeUsersSince(CarbonImmutable $since): Collection
    {
        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where(fn (Builder $q) => $q->where('last_used_at', '>=', $since)->orWhere('created_at', '>=', $since))
            ->pluck('tokenable_id');

        $logins = DB::table('auditlogs')
            ->where('action', AuditService::LOGIN_SUCCEEDED)
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->pluck('user_id');

        $writers = collect(['expenses', 'incomes'])->flatMap(
            fn (string $table) => DB::table($table)->where('created_at', '>=', $since)->distinct()->pluck('user_id')
        );

        return $tokens->merge($logins)->merge($writers)->map(fn ($id) => (string) $id)->unique()->values();
    }

    private function usersWithOperations(): int
    {
        return collect(['expenses', 'incomes'])
            ->flatMap(fn (string $table) => DB::table($table)->distinct()->pluck('user_id'))
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->count();
    }

    /** @return array<string, mixed> */
    private function signups(CarbonImmutable $now): array
    {
        $dates = User::query()->pluck('created_at')->filter()->map(fn ($d) => CarbonImmutable::parse($d));

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[$now->startOfMonth()->subMonths($i)->format('Y-m')] = 0;
        }
        foreach ($dates as $date) {
            $key = $date->format('Y-m');
            if (array_key_exists($key, $months)) {
                $months[$key]++;
            }
        }

        // Cumul : nombre de comptes à la fin de chaque mois.
        $before = $dates->filter(fn (CarbonImmutable $d) => $d->lt($now->startOfMonth()->subMonths(11)))->count();
        $series = [];
        foreach ($months as $month => $count) {
            $before += $count;
            $series[] = ['month' => $month, 'count' => $count, 'total' => $before];
        }

        return ['monthly' => $series];
    }

    /**
     * Activité des 30 derniers jours, jour par jour.
     *
     * @return list<array<string, int|string>>
     */
    private function activity(CarbonImmutable $now): array
    {
        $since = $now->subDays(29)->startOfDay();
        $days = [];
        for ($d = $since; $d->lte($now); $d = $d->addDay()) {
            $days[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'expenses' => 0, 'incomes' => 0, 'signups' => 0, 'logins' => 0, 'active_users' => []];
        }

        $bump = function (iterable $rows, string $field) use (&$days): void {
            foreach ($rows as $row) {
                $key = CarbonImmutable::parse($row->created_at)->format('Y-m-d');
                if (! isset($days[$key])) {
                    continue;
                }
                $days[$key][$field]++;
                if (isset($row->user_id)) {
                    $days[$key]['active_users'][(string) $row->user_id] = true;
                }
            }
        };

        $bump(DB::table('expenses')->where('created_at', '>=', $since)->get(['created_at', 'user_id']), 'expenses');
        $bump(DB::table('incomes')->where('created_at', '>=', $since)->get(['created_at', 'user_id']), 'incomes');
        $bump(DB::table('users')->where('created_at', '>=', $since)->get(['created_at']), 'signups');
        $bump(DB::table('auditlogs')->where('action', AuditService::LOGIN_SUCCEEDED)->where('created_at', '>=', $since)->get(['created_at', 'user_id']), 'logins');

        $series = [];
        foreach ($days as $day) {
            $series[] = [
                'date' => $day['date'],
                'expenses' => $day['expenses'],
                'incomes' => $day['incomes'],
                'signups' => $day['signups'],
                'logins' => $day['logins'],
                'active_users' => count($day['active_users']),
            ];
        }

        return $series;
    }

    /**
     * Appareils des sessions ouvertes au cours des 30 derniers jours.
     *
     * @return list<array{platform: string, sessions: int, users: int}>
     */
    private function platforms(CarbonImmutable $now): array
    {
        $since = $now->subDays(30);
        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where(fn (Builder $q) => $q->where('last_used_at', '>=', $since)->orWhere('created_at', '>=', $since))
            ->get(['tokenable_id', 'user_agent']);

        return $tokens
            ->groupBy(fn ($t) => UserAgentParser::platform($t->user_agent))
            ->map(fn (Collection $rows, string $platform) => [
                'platform' => $platform,
                'sessions' => $rows->count(),
                'users' => $rows->pluck('tokenable_id')->unique()->count(),
            ])
            ->sortByDesc('users')
            ->values()
            ->all();
    }

    /**
     * Usage de chaque fonctionnalité, de la plus utilisée à la moins utilisée.
     *
     * @return list<array<string, int|string>>
     */
    private function features(CarbonImmutable $now): array
    {
        $since = $now->subDays(30);
        $rows = [];

        foreach (self::FEATURES as $key => $feature) {
            $query = fn () => DB::table($feature['table'])->where($feature['where'] ?? []);

            $rows[] = [
                'key' => $key,
                'label' => $feature['label'],
                'total' => $query()->count(),
                'users' => $query()->distinct()->count('user_id'),
                'last_30_days' => $query()->where('created_at', '>=', $since)->count(),
                'users_30_days' => $query()->where('created_at', '>=', $since)->distinct()->count('user_id'),
            ];
        }

        usort($rows, fn (array $a, array $b) => [$b['users'], $b['total']] <=> [$a['users'], $a['total']]);

        return $rows;
    }

    /**
     * Catégories de dépenses les plus utilisées (par nom : chaque compte a les siennes).
     *
     * @return list<array<string, int|string>>
     */
    private function topCategories(): array
    {
        return DB::table('expenses')
            ->join('categories', 'categories.id', '=', 'expenses.category_id')
            ->groupBy('categories.name')
            ->orderByDesc('operations')
            ->limit(10)
            ->get([
                'categories.name as name',
                DB::raw('count(*) as operations'),
                DB::raw('count(distinct expenses.user_id) as users'),
            ])
            ->map(fn ($r) => ['name' => (string) $r->name, 'operations' => (int) $r->operations, 'users' => (int) $r->users])
            ->all();
    }

    /** @return array<string, mixed> */
    private function currencies(): array
    {
        $volume = function (string $table): array {
            return DB::table($table)
                ->groupBy('currency_code')
                ->orderByDesc('operations')
                ->get([
                    'currency_code as currency',
                    DB::raw('count(*) as operations'),
                    DB::raw('sum(amount) as amount'),
                ])
                ->map(fn ($r) => ['currency' => (string) $r->currency, 'operations' => (int) $r->operations, 'amount' => round((float) $r->amount, 2)])
                ->all();
        };

        return [
            'users' => DB::table('users')
                ->groupBy('currency_code')
                ->orderByDesc('users')
                ->get(['currency_code as currency', DB::raw('count(*) as users')])
                ->map(fn ($r) => ['currency' => (string) ($r->currency ?? '—'), 'users' => (int) $r->users])
                ->all(),
            'expenses' => $volume('expenses'),
            'incomes' => $volume('incomes'),
        ];
    }

    /** @return array<string, int> */
    private function security(CarbonImmutable $now): array
    {
        $since = $now->subDays(30);
        $count = fn (string $action) => DB::table('auditlogs')->where('action', $action)->where('created_at', '>=', $since)->count();

        return [
            'logins_30_days' => $count(AuditService::LOGIN_SUCCEEDED),
            'failed_logins_30_days' => $count(AuditService::LOGIN_FAILED),
            'two_factor_failures_30_days' => $count(AuditService::TWO_FACTOR_CHALLENGE_FAILED),
            'accounts_deleted_30_days' => $count(AuditService::ACCOUNT_DELETED),
            'open_sessions' => DB::table('personal_access_tokens')
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->count(),
        ];
    }
}
