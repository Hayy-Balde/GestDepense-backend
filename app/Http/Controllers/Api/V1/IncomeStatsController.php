<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Income;
use App\Services\ReportingCurrency;
use Carbon\Carbon;
use Illuminate\Http\Request;

class IncomeStatsController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $month = (int) $request->query('month', Carbon::now()->month);
        $year = (int) $request->query('year', Carbon::now()->year);

        $query = Income::where('incomes.user_id', $userId)
            ->whereYear('date', $year)
            ->whereMonth('date', $month);

        $money = app(ReportingCurrency::class);
        $total = $money->sum($query, $userId);
        $count = (clone $query)->count();

        $categories = Category::where('user_id', $userId)->get()->keyBy('id');
        $byCategory = $money->sumBy(clone $query, 'incomes.category_id', $userId, 'incomes.amount', 'incomes.currency_code')
            ->map(function ($row) use ($total, $categories) {
                $cat = $categories->get($row->key);

                return [
                    'category_id' => $row->key,
                    'category' => $cat->name ?? 'Autre',
                    'icon' => $cat->icon ?? null,
                    'amount' => $row->total,
                    'percentage' => $total > 0 ? round(($row->total / $total) * 100, 1) : 0,
                ];
            })
            ->values();

        // Last month for comparison
        $lastMonth = Carbon::createFromDate($year, $month, 1)->subMonth();
        $lastMonthTotal = $money->sum(Income::where('user_id', $userId)
            ->whereYear('date', $lastMonth->year)
            ->whereMonth('date', $lastMonth->month), $userId);

        $vsLastMonth = $lastMonthTotal > 0
            ? round(((($total - $lastMonthTotal) / $lastMonthTotal) * 100), 1)
            : ($total > 0 ? 100 : 0);

        return response()->json([
            'total' => $total,
            'count' => $count,
            'average' => $count > 0 ? round($total / $count, 2) : 0,
            'by_category' => $byCategory,
            'by_month' => [],
            'vs_last_month' => $vsLastMonth,
        ]);
    }
}
