<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloque les routes métier tant que l'adresse email n'est pas vérifiée.
 *
 * Le code `email_verification_required` permet au frontend de distinguer ce
 * refus d'une simple expiration de session (401) ou d'un manque de droits.
 */
class EnsureEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Votre adresse email doit être vérifiée.',
                'code' => 'email_verification_required',
            ], 403);
        }

        return $next($request);
    }
}
