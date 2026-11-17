<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Services\CurrencyConverter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Taux de conversion vers la devise du profil.
 *
 * Les pages qui totalisent côté client (caisses, épargne, abonnements,
 * dettes, factures) les utilisent pour additionner des montants exprimés
 * dans des devises différentes. Une devise sans taux est listée dans
 * `missing` : le client l'exclut du total et le signale, plutôt que
 * d'additionner des euros et des francs guinéens.
 */
class ReportingRateController extends Controller
{
    public function index(Request $request, CurrencyConverter $converter): JsonResponse
    {
        $profile = (string) ($request->user()->currency_code ?: 'EUR');

        $rates = [];
        $missing = [];

        foreach (Currency::query()->pluck('code') as $code) {
            $code = (string) $code;
            $rate = $converter->rate($code, $profile);

            if ($rate === null) {
                $missing[] = $code;
            } else {
                $rates[$code] = $rate;
            }
        }

        $rates[$profile] = 1.0;

        return response()->json([
            'currency' => $profile,
            'rates' => $rates,
            'missing' => array_values(array_diff($missing, [$profile])),
        ]);
    }
}
