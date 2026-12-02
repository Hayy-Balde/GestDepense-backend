<?php

namespace App\Providers;

use App\Repositories\ExpenseRepository;
use App\Repositories\Interfaces\ExpenseRepositoryInterface;
use App\Services\ReportingCurrency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ExpenseRepositoryInterface::class, ExpenseRepository::class);
        // Une instance par requête : les devises sans taux s'y accumulent.
        $this->app->scoped(ReportingCurrency::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pour les JsonResource
        JsonResource::withoutWrapping();

        // Brevo par son API HTTPS : Render (offre gratuite) bloque le SMTP
        // sortant (ports 25, 465 et 587). MAIL_MAILER=brevo + BREVO_API_KEY.
        Mail::extend('brevo', fn () => (new BrevoTransportFactory)->create(
            new Dsn('brevo+api', 'default', (string) config('services.brevo.key')),
        ));

        // Optionnel : Forcer l'encodage JSON par défaut
        JsonResponse::macro('customEncoding', function ($data) {
            return response()->json($data, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }
}
