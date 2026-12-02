<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Écritures rejouables sans doublon (en-tête `Idempotency-Key`).
 *
 * Le mode hors ligne du frontend met les écritures en file d'attente et les
 * renvoie au retour du réseau. Si la connexion tombe après que l'API a
 * enregistré une dépense mais avant que la réponse n'arrive, l'appli la
 * renverra : sans cette protection, la dépense serait créée deux fois.
 *
 * La première réponse (2xx ou 4xx) est mémorisée 24 h par utilisateur et par
 * clé ; une requête rejouée avec la même clé reçoit la même réponse, marquée
 * `Idempotent-Replayed: true`, sans rien exécuter. Les erreurs 5xx ne sont pas
 * mémorisées : la même clé peut être retentée.
 */
class EnsureIdempotentWrite
{
    public const HEADER = 'Idempotency-Key';

    private const TTL_SECONDS = 86400;

    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{16,100}$/';

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);

        if ($key === null || $request->isMethodSafe() || $request->user() === null) {
            return $next($request);
        }

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return new JsonResponse(['message' => 'En-tête Idempotency-Key invalide.'], 400);
        }

        $cacheKey = 'idempotency:'.$request->user()->getAuthIdentifier().':'.hash('sha256', $key);
        $fingerprint = hash('sha256', $request->method().' '.$request->path().' '.$request->getContent());

        $stored = Cache::get($cacheKey);

        if (is_array($stored)) {
            return $this->replay($stored, $fingerprint);
        }

        // Deux envois simultanés de la même écriture : un seul s'exécute.
        $lock = Cache::lock($cacheKey.':lock', 30);

        if (! $lock->get()) {
            return new JsonResponse([
                'message' => 'Cette opération est déjà en cours de traitement.',
                'code' => 'idempotency_in_progress',
            ], 409);
        }

        try {
            // Relecture après le verrou : l'autre requête a pu terminer entre-temps.
            $stored = Cache::get($cacheKey);

            if (is_array($stored)) {
                return $this->replay($stored, $fingerprint);
            }

            $response = $next($request);

            if ($response->getStatusCode() < 500) {
                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'content' => $response->getContent(),
                    'content_type' => $response->headers->get('Content-Type', 'application/json'),
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array{fingerprint: string, status: int, content: string|false, content_type: string}  $stored
     */
    private function replay(array $stored, string $fingerprint): Response
    {
        // Même clé pour une autre requête : erreur du client, jamais la
        // réponse d'une autre opération.
        if (! hash_equals($stored['fingerprint'], $fingerprint)) {
            return new JsonResponse([
                'message' => 'Cette clé Idempotency-Key a déjà servi pour une autre requête.',
                'code' => 'idempotency_key_reused',
            ], 422);
        }

        return new Response((string) $stored['content'], $stored['status'], [
            'Content-Type' => $stored['content_type'],
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
