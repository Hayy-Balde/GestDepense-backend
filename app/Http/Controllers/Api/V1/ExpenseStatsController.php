<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Expense;
use App\Services\ReportingCurrency;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ExpenseStatsController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $month = (int) $request->query('month', Carbon::now()->month);
        $year = (int) $request->query('year', Carbon::now()->year);

        $query = Expense::where('expenses.user_id', $userId)
            ->whereYear('date', $year)
            ->whereMonth('date', $month);

        $money = app(ReportingCurrency::class);
        $total = $money->sum($query, $userId);
        $count = (clone $query)->count();

        $categories = Category::where('user_id', $userId)->get()->keyBy('id');
        $byCategory = $money->sumBy(clone $query, 'expenses.category_id', $userId, 'expenses.amount', 'expenses.currency_code')
            ->map(function ($row) use ($total, $categories) {
                $cat = $categories->get($row->key);

                return [
                    'category_id' => $row->key,
                    'category' => $cat->name ?? 'Autre',
                    'icon' => $cat->icon ?? null,
                    'color' => $cat->color ?? null,
                    'amount' => $row->total,
                    'count' => $row->cnt,
                    'percentage' => $total > 0 ? round(($row->total / $total) * 100, 1) : 0,
                ];
            })
            ->values();

        // Catégorie la plus fréquente : celle qui a le plus grand nombre de dépenses
        $mostFrequent = $byCategory->count()
            ? $byCategory->sortByDesc('count')->first()
            : null;

        // Catégorie avec le plus gros montant
        $highestAmount = $byCategory->count()
            ? $byCategory->sortByDesc('amount')->first()
            : null;

        // Mois précédent pour la comparaison
        $lastMonth = Carbon::createFromDate($year, $month, 1)->subMonth();
        $lastMonthTotal = $money->sum(Expense::where('user_id', $userId)
            ->whereYear('date', $lastMonth->year)
            ->whereMonth('date', $lastMonth->month), $userId);
        $lastMonthCount = (int) Expense::where('user_id', $userId)
            ->whereYear('date', $lastMonth->year)
            ->whereMonth('date', $lastMonth->month)
            ->count();

        $vsLastMonth = $lastMonthTotal > 0
            ? round(((($total - $lastMonthTotal) / $lastMonthTotal) * 100), 1)
            : ($total > 0 ? 100 : 0);

        $prevAverage = $lastMonthCount > 0 ? round($lastMonthTotal / $lastMonthCount, 2) : 0;

        return response()->json([
            'total' => $total,
            'count' => $count,
            'average' => $count > 0 ? round($total / $count, 2) : 0,
            'prev_average' => $prevAverage,
            'prev_total' => $lastMonthTotal,
            'vs_last_month' => $vsLastMonth,
            'by_category' => $byCategory,
            'most_frequent_category' => $mostFrequent,
            'highest_amount_category' => $highestAmount,
        ]);
    }
}
