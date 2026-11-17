<?php

use App\Exceptions\BusinessException;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureUserIsAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth' => Authenticate::class,
            'admin' => EnsureUserIsAdmin::class,
            'verified' => EnsureEmailIsVerified::class,
            'throttle:auth' => ThrottleRequests::class.':auth',
            'throttle:api' => ThrottleRequests::class.':api',
            'throttle:sensitive' => ThrottleRequests::class.':sensitive',
            'throttle:verification' => ThrottleRequests::class.':verification',
        ]);

        // Les routes API sont stateless (jeton Bearer) : pas de cookie de
        // session à protéger, le CSRF n'a donc pas lieu d'être. En revanche
        // elles doivent toutes être soumises à un quota, sinon login comme
        // endpoints métier sont endlessly appelables (force brute, énumération).
        $middleware->api(prepend: [
            ThrottleRequests::class.':api',
        ]);

        // En production, l'API peut être publiée derrière un proxy : sans
        // cela, $request->ip() vaut l'IP du proxy pour tout le monde, ce qui
        // rendrait le rate limiting global (une seule IP) et la journalisation
        // des IP inutilisables.
        //
        // On ne fait plus confiance à tous les proxies par défaut : un client
        // qui atteindrait l'API directement pourrait forger X-Forwarded-For et
        // contourner le rate limiting. La liste vient de TRUSTED_PROXIES ; en
        // local, seul le proxy Apache (loopback) est autorisé.
        $trustedProxies = env('TRUSTED_PROXIES');

        if ($trustedProxies === null || $trustedProxies === '') {
            $trustedProxies = ['127.0.0.1', '::1'];
        } elseif ($trustedProxies !== '*') {
            $trustedProxies = array_map('trim', explode(',', $trustedProxies));
        }

        $middleware->trustProxies(at: $trustedProxies);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Refus métier attendus (solde insuffisant, quota de caisse…) : ils
        // sont renvoyés en 422 à l'utilisateur et n'ont rien à faire dans les
        // journaux d'erreurs, où ils masqueraient les vraies pannes.
        $exceptions->dontReport(BusinessException::class);

        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });

        $exceptions->render(function (BusinessException $e, Request $request) {
            return response()->json(['message' => $e->getMessage()], 422);
        });
    })->create();
