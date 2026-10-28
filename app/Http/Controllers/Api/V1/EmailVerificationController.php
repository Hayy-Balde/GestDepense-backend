<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class EmailVerificationController extends Controller
{
    /**
     * Vérifie le lien signé reçu par email.
     *
     * La route est publique : le lien contient une signature temporaire, et
     * l'utilisateur peut donc cliquer depuis un autre navigateur que celui où
     * il s'est inscrit. Aucun jeton Bearer n'est nécessaire.
     */
    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');

        if (! URL::hasValidSignature($request)) {
            return redirect()->away($frontendUrl.'/verifier-email?error=invalid_signature');
        }

        $user = User::find($id);

        if ($user === null || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect()->away($frontendUrl.'/verifier-email?error=invalid_link');
        }

        if (! $user->hasVerifiedEmail()) {
            if ($user->markEmailAsVerified()) {
                event(new Verified($user));
            }
        }

        return redirect()->away($frontendUrl.'/verifier-email?verified=true');
    }

    /**
     * Renvoie l'email de vérification à l'utilisateur authentifié.
     *
     * Cette route reste accessible aux comptes non vérifiés : sinon un
     * utilisateur bloqué ne pourrait jamais demander un nouveau lien.
     */
    public function resend(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Votre adresse email est déjà vérifiée.',
            ]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'message' => 'Un nouvel email de vérification vous a été envoyé.',
        ]);
    }
}
