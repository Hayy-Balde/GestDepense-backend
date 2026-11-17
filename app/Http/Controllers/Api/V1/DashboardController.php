<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Caisse;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Saving;
use App\Services\CashFlowService;
use App\Services\ReportingCurrency;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly CashFlowService $cashFlow,
        private readonly ReportingCurrency $money,
    ) {}

    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $month = (int) $request->query('month', Carbon::now()->month);
        $year = (int) $request->query('year', Carbon::now()->year);

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        // Debt movements are real cash flows, so they belong in every total here.
        $flow = $this->cashFlow->forPeriod($userId, $start, $end);

        $totalExpenses = $this->money->sum(Expense::where('user_id', $userId)
            ->whereBetween('date', [$start, $end]), $userId) + $flow['out'];

        $totalIncomes = $this->money->sum(Income::where('user_id', $userId)
            ->whereBetween('date', [$start, $end]), $userId) + $flow['in'];

        $availableBalance = $this->money->sum(Account::where('user_id', $userId), $userId, 'balance');

        // L'argent immobilisé dans les caisses est mobilisable, il ne doit donc
        // pas rester invisible : on l'expose à part plutôt que de le fusionner
        // dans available_balance, dont la définition est « somme des comptes ».
        $caissesAvailable = (float) Caisse::where('user_id', $userId)
            ->where('status', 'active')
            ->get()
            ->sum(fn (Caisse $c) => $this->money->convert((float) $c->budget_amount - (float) $c->spent_amount, $c->currency_code, $userId));
        $totalSavings = $this->money->sum(Saving::where('user_id', $userId), $userId, 'current_amount');

        // Tendances vs mois précédent
        $prevStart = $start->copy()->subMonth();
        $prevEnd = $prevStart->copy()->endOfMonth();
        $prevFlow = $this->cashFlow->forPeriod($userId, $prevStart, $prevEnd);

        $prevExpenses = $this->money->sum(Expense::where('user_id', $userId)
            ->whereBetween('date', [$prevStart, $prevEnd]), $userId) + $prevFlow['out'];
        $prevIncomes = $this->money->sum(Income::where('user_id', $userId)
            ->whereBetween('date', [$prevStart, $prevEnd]), $userId) + $prevFlow['in'];

        $expenseTrend = $prevExpenses > 0
            ? round((($totalExpenses - $prevExpenses) / $prevExpenses) * 100, 1)
            : ($totalExpenses > 0 ? 100 : 0);

        $incomeTrend = $prevIncomes > 0
            ? round((($totalIncomes - $prevIncomes) / $prevIncomes) * 100, 1)
            : ($totalIncomes > 0 ? 100 : 0);

        $savingsRate = $totalIncomes > 0
            ? round((($totalIncomes - $totalExpenses) / $totalIncomes) * 100, 1)
            : 0;

        // Jour et semaine (mois en cours)
        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();

        $weekStart = $now->copy()->startOfWeek();
        $weekEnd = $now->copy()->endOfWeek();

        $todayFlow = $this->cashFlow->forPeriod($userId, $todayStart, $todayEnd);
        $weekFlow = $this->cashFlow->forPeriod($userId, $weekStart, $weekEnd);

        $todayExpenses = $this->money->sum(Expense::where('user_id', $userId)
            ->whereBetween('date', [$todayStart, $todayEnd]), $userId) + $todayFlow['out'];
        $todayIncomes = $this->money->sum(Income::where('user_id', $userId)
            ->whereBetween('date', [$todayStart, $todayEnd]), $userId) + $todayFlow['in'];
        $weekExpenses = $this->money->sum(Expense::where('user_id', $userId)
            ->whereBetween('date', [$weekStart, $weekEnd]), $userId) + $weekFlow['out'];
        $weekIncomes = $this->money->sum(Income::where('user_id', $userId)
            ->whereBetween('date', [$weekStart, $weekEnd]), $userId) + $weekFlow['in'];

        return response()->json([
            'total_expenses' => round($totalExpenses, 2),
            'total_incomes' => round($totalIncomes, 2),
            'available_balance' => $availableBalance,
            'total_savings' => $totalSavings,
            'expense_trend' => $expenseTrend,
            'income_trend' => $incomeTrend,
            'savings_rate' => $savingsRate,
            'burn_rate' => $totalExpenses > 0 ? round($totalExpenses / Carbon::now()->day, 2) : 0,
            'today_expenses' => round($todayExpenses, 2),
            'today_incomes' => round($todayIncomes, 2),
            'week_expenses' => round($weekExpenses, 2),
            'week_incomes' => round($weekIncomes, 2),
            'debt_in' => $flow['debts']['in'],
            'debt_out' => $flow['debts']['out'],
            'invoice_in' => $flow['invoices']['in'],
            'invoice_out' => $flow['invoices']['out'],
            'subscription_out' => $flow['subscriptions']['out'],
            'caisses_available' => round($caissesAvailable, 2),
            // Tous les montants sont exprimés dans la devise du profil.
            'currency_code' => $this->money->of($userId),
            // Devises sans taux : leurs montants sont exclus des totaux.
            'missing_rates' => $this->money->missing(),
        ]);
    }
}
