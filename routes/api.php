<?php

use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Middleware\EnsureIdempotentWrite;
use App\Http\Middleware\RejectStaleWrite;
use Illuminate\Support\Facades\Route;

// Social Auth (without prefix — full URL needed for OAuth redirects)
Route::get('auth/{provider}/redirect', 'App\Http\Controllers\Api\V1\SocialAuthController@redirect');
Route::get('auth/{provider}/callback', 'App\Http\Controllers\Api\V1\SocialAuthController@callback');
// Échange du code de passerelle contre un jeton : en POST, pour que le code
// n'apparaisse dans aucun journal d'accès.
Route::post('auth/oauth/exchange', 'App\Http\Controllers\Api\V1\SocialAuthController@exchange')
    ->middleware('throttle:sensitive');

// Auth Routes
Route::prefix('v1/auth')->group(function () {
    // Lien signé envoyé par email : accessible sans jeton, car il peut être
    // ouvert depuis n'importe quel appareil.
    Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware('throttle:6,1')
        ->name('verification.verify');

    Route::post('register', 'App\Http\Controllers\Api\V1\AuthController@register')->middleware('throttle:auth');
    Route::post('login', 'App\Http\Controllers\Api\V1\AuthController@login')->middleware('throttle:auth');
    Route::post('login/2fa', 'App\Http\Controllers\Api\V1\AuthController@verifyTwoFactorLogin')->middleware('throttle:sensitive');
    Route::post('forgot-password', 'App\Http\Controllers\Api\V1\AuthController@forgotPassword')->middleware('throttle:auth');
    Route::post('reset-password', 'App\Http\Controllers\Api\V1\AuthController@resetPassword')->middleware('throttle:sensitive');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', 'App\Http\Controllers\Api\V1\AuthController@logout');
        // `/user` reste accessible aux comptes non vérifiés : le frontend en a
        // besoin pour savoir où rediriger après un rechargement de page.
        Route::get('user', 'App\Http\Controllers\Api\V1\AuthController@user');
        Route::post('verify-password', 'App\Http\Controllers\Api\V1\AuthController@verifyPassword');
        Route::post('email/verification-notification', [EmailVerificationController::class, 'resend'])
            ->middleware('throttle:verification');

        Route::middleware('verified')->group(function () {
            Route::put('user', 'App\Http\Controllers\Api\V1\AuthController@updateProfile');

            // Settings
            Route::get('profile', [SettingsController::class, 'profile']);
            Route::put('profile', [SettingsController::class, 'updateProfile']);
            Route::put('preferences', [SettingsController::class, 'updatePreferences']);
            Route::put('password', [SettingsController::class, 'updatePassword'])->middleware('throttle:sensitive');
            Route::delete('account', [SettingsController::class, 'deleteAccount'])->middleware('throttle:sensitive');

            // Sessions
            Route::get('sessions', [SettingsController::class, 'sessions']);
            Route::delete('sessions/{id}', [SettingsController::class, 'revokeSession']);

            // Avatar
            Route::post('avatar', [SettingsController::class, 'updateAvatar']);

            // Tutoriel de première connexion (terminé ou ignoré)
            Route::post('onboarding/complete', [SettingsController::class, 'completeOnboarding']);

            // 2FA
            Route::get('2fa', [SettingsController::class, 'twoFactorStatus']);
            Route::post('2fa/enable', [SettingsController::class, 'enable2fa'])->middleware('throttle:sensitive');
            Route::post('2fa/verify', [SettingsController::class, 'verify2fa'])->middleware('throttle:sensitive');
            Route::post('2fa/disable', [SettingsController::class, 'disable2fa'])->middleware('throttle:sensitive');
        });
    });
});

// Protected API Routes
// Écritures différées du mode hors ligne : rejouables sans doublon
// (Idempotency-Key) et refusées en 409 si la ligne a changé entre-temps.
Route::prefix('v1')->middleware([
    'auth:sanctum',
    'verified',
    EnsureIdempotentWrite::class,
    RejectStaleWrite::class,
])->group(function () {
    // Taux de conversion vers la devise du profil (totaux côté client)
    Route::get('reporting-rates', 'App\Http\Controllers\Api\V1\ReportingRateController@index');

    // Accounts
    Route::get('accounts/summary', 'App\Http\Controllers\Api\V1\AccountController@summary');
    Route::apiResource('accounts', 'App\Http\Controllers\Api\V1\AccountController');

    // Expenses
    Route::get('expenses/stats', 'App\Http\Controllers\Api\V1\ExpenseStatsController@index');
    Route::get('expenses/export', 'App\Http\Controllers\Api\V1\ExpenseController@export');
    Route::apiResource('expenses', 'App\Http\Controllers\Api\V1\ExpenseController');

    // Incomes
    Route::get('incomes/stats', 'App\Http\Controllers\Api\V1\IncomeStatsController@index');
    Route::apiResource('incomes', 'App\Http\Controllers\Api\V1\IncomeController');

    // Quick Entries (saisie rapide / ajout massif)
    Route::post('quick-entries', 'App\Http\Controllers\Api\V1\QuickEntryController@store');

    // Categories
    Route::post('categories/restore-defaults', 'App\Http\Controllers\Api\V1\CategoryController@restoreDefaults');
    Route::apiResource('categories', 'App\Http\Controllers\Api\V1\CategoryController')->only(['index', 'store', 'update', 'destroy']);

    // App Config / Config tables
    Route::get('config', 'App\Http\Controllers\Api\V1\ConfigController@index');
    Route::resource('config/account-types', 'App\Http\Controllers\Api\V1\AccountTypeController')->parameters(['account-types' => 'value']);
    Route::resource('config/payment-methods', 'App\Http\Controllers\Api\V1\PaymentMethodController')->parameters(['payment-methods' => 'value']);
    Route::resource('config/billing-cycles', 'App\Http\Controllers\Api\V1\BillingCycleController')->parameters(['billing-cycles' => 'value']);
    Route::resource('config/debt-types', 'App\Http\Controllers\Api\V1\DebtTypeController')->parameters(['debt-types' => 'value']);
    Route::resource('config/currencies', 'App\Http\Controllers\Api\V1\CurrencyController')->parameters(['currencies' => 'value']);

    // Caisses
    Route::get('caisses/{id}/stats', 'App\Http\Controllers\Api\V1\CaisseController@stats');
    Route::post('caisses/{id}/fund', 'App\Http\Controllers\Api\V1\CaisseController@fund');
    Route::post('caisses/{id}/close', 'App\Http\Controllers\Api\V1\CaisseController@close');
    Route::post('caisses/{id}/transfer', 'App\Http\Controllers\Api\V1\CaisseController@transfer');
    Route::apiResource('caisses', 'App\Http\Controllers\Api\V1\CaisseController')->only(['index', 'store', 'show', 'update', 'destroy']);

    // Movements (history of all money movements)
    Route::get('movements/stats', 'App\Http\Controllers\Api\V1\MovementController@stats');
    Route::get('movements', 'App\Http\Controllers\Api\V1\MovementController@index');

    // Account money operations
    Route::post('accounts/{id}/apport', 'App\Http\Controllers\Api\V1\AccountController@apport');
    Route::post('accounts/{id}/regulate', 'App\Http\Controllers\Api\V1\AccountController@regulate');
    Route::post('accounts/{id}/transfer', 'App\Http\Controllers\Api\V1\AccountController@transfer');

    // Reports
    Route::get('reports/summary', 'App\Http\Controllers\Api\V1\ReportController@summary');

    // Savings
    Route::post('savings/{id}/deposit', 'App\Http\Controllers\Api\V1\SavingController@deposit');
    Route::post('savings/{id}/withdraw', 'App\Http\Controllers\Api\V1\SavingController@withdraw');
    Route::apiResource('savings', 'App\Http\Controllers\Api\V1\SavingController')->only(['index', 'store', 'update', 'destroy']);

    // Budgets
    Route::get('budgets/by-category', 'App\Http\Controllers\Api\V1\BudgetController@byCategory');
    Route::get('budgets/{month}/{year}', 'App\Http\Controllers\Api\V1\BudgetController@getByMonth');
    Route::apiResource('budgets', 'App\Http\Controllers\Api\V1\BudgetController')->only(['index', 'store']);

    // Subscriptions
    Route::post('subscriptions/{id}/pay', 'App\Http\Controllers\Api\V1\SubscriptionController@pay');
    Route::put('subscriptions/{id}/toggle', 'App\Http\Controllers\Api\V1\SubscriptionController@toggle');
    Route::apiResource('subscriptions', 'App\Http\Controllers\Api\V1\SubscriptionController')->only(['index', 'store', 'update', 'destroy']);

    // Debts
    Route::post('debts/{id}/payments', 'App\Http\Controllers\Api\V1\DebtController@payment');
    Route::apiResource('debts', 'App\Http\Controllers\Api\V1\DebtController')->only(['index', 'store', 'update', 'destroy']);

    // Invoices (factures)
    Route::post('invoices/{id}/payments', 'App\Http\Controllers\Api\V1\InvoiceController@payment');
    Route::apiResource('invoices', 'App\Http\Controllers\Api\V1\InvoiceController')->only(['index', 'store', 'update', 'destroy']);

    // Dashboard
    Route::prefix('dashboard')->group(function () {
        Route::get('/', 'App\Http\Controllers\Api\V1\DashboardController@index');
    });

    // Analytics
    Route::prefix('analytics')->group(function () {
        Route::get('trends', 'App\Http\Controllers\Api\V1\AnalyticsController@trends');
        Route::get('breakdown', 'App\Http\Controllers\Api\V1\AnalyticsController@breakdown');
        Route::get('monthly', 'App\Http\Controllers\Api\V1\AnalyticsController@monthly');
    });

    // Notifications
    Route::get('notifications', 'App\Http\Controllers\Api\V1\NotificationController@index');
    Route::put('notifications/{id}/read', 'App\Http\Controllers\Api\V1\NotificationController@read');

    // Recherche globale
    Route::get('search', 'App\Http\Controllers\Api\V1\SearchController@search');
});

// Espace d'administration : vue d'ensemble de la plateforme.
Route::prefix('v1/admin')->middleware(['auth:sanctum', 'verified', 'admin', 'throttle:60,1'])->group(function () {
    Route::get('overview', [AdminController::class, 'overview']);
    Route::get('users', [AdminController::class, 'users']);
});
