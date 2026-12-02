<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Expense;
use App\Models\Income;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conflits d'écriture différée (en-tête `X-Expected-Updated-At`).
 *
 * Une modification ou suppression saisie hors ligne porte la date
 * `updated_at` de la version que l'utilisateur avait sous les yeux. Si la
 * ligne a changé depuis (autre appareil, autre onglet), l'écriture est
 * refusée en 409 avec la version actuelle : l'appli demande alors à
 * l'utilisateur de choisir, au lieu d'écraser silencieusement.
 *
 * Sans l'en-tête, la requête passe telle quelle (écritures en ligne, ou
 * choix explicite « écraser » de l'utilisateur).
 */
class RejectStaleWrite
{
    public const HEADER = 'X-Expected-Updated-At';

    /** @var array<string, class-string<Model>> paramètre de route → modèle */
    private const MODELS = [
        'expense' => Expense::class,
        'income' => Income::class,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $expected = $request->headers->get(self::HEADER);

        if ($expected === null || ! in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        foreach (self::MODELS as $parameter => $modelClass) {
            $id = $request->route($parameter);

            if (! is_string($id) || $id === '') {
                continue;
            }

            // Portée utilisateur assurée par le scope global BelongsToUser.
            $current = $modelClass::query()->find($id);

            if ($current === null) {
                // Déjà supprimée : une suppression différée a atteint son but,
                // une modification relève du 404 habituel du contrôleur.
                if ($request->isMethod('DELETE')) {
                    return new JsonResponse([
                        'message' => 'Cette opération avait déjà été supprimée.',
                        'code' => 'already_deleted',
                    ], 200);
                }

                return $next($request);
            }

            try {
                $expectedAt = Carbon::parse($expected);
            } catch (\Throwable) {
                return new JsonResponse(['message' => 'En-tête '.self::HEADER.' invalide.'], 400);
            }

            if ($current->updated_at !== null && $current->updated_at->getTimestamp() !== $expectedAt->getTimestamp()) {
                return new JsonResponse([
                    'message' => 'Cette opération a été modifiée sur un autre appareil depuis votre saisie hors ligne.',
                    'code' => 'conflict',
                    'current' => $current,
                ], 409);
            }
        }

        return $next($request);
    }
}
