<?php

use App\Jobs\ProcessRecurringExpenses;
use App\Jobs\ProcessSubscriptionPayments;
use App\Jobs\RefreshExchangeRates;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/**
 * Plan des tâches.
 *
 * Le projet ne possédait aucun planificateur : les jobs de renouvellement
 * étaient donc présents en base de code mais jamais exécutés. Un cron (ou un
 * timer systemd) doit appeler `php artisan schedule:run` chaque minute pour
 * exécuter les tâches déclarées ici.
 */
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Les abonnements dont l'échéance est passée sont renouvelés chaque jour.
// `withoutOverlapping` évite qu'une exécution longue ne se superpose à la
// suivante, ce qui débiterait deux fois le même abonnement.
// Les taux sont rafraîchis avant les renouvellements, qui peuvent convertir
// des montants entre devises.
Schedule::job(new RefreshExchangeRates)
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ProcessSubscriptionPayments)
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ProcessRecurringExpenses)
    ->dailyAt('06:15')
    ->withoutOverlapping()
    ->onOneServer();

// Purge des jetons expirés : la colonne `expires_at` est renseignée, mais
// personne ne supprimait les lignes, qui accumulaient indéfiniment.
// Sanctum 4 n'expose pas de méthode `Sanctum::pruneExpiredTokens()` : la purge
// passe par la commande artisan fournie par le package.
Schedule::command('sanctum:prune-expired --hours=24')
    ->hourly()
    ->name('prune-expired-tokens');
