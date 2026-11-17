<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use OTPHP\TOTP;

class SettingsController extends Controller
{
    public function __construct(
        protected AuditService $audit,
    ) {}

    public function profile(Request $request)
    {
        return response()->json($request->user());
    }

    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
        ]);

        $request->user()->update($validated);

        return response()->json([
            'message' => 'Profil mis à jour avec succès.',
            'user' => $request->user()->fresh(),
        ]);
    }

    public function updatePreferences(Request $request)
    {
        $request->validate([
            'currency_code' => 'sometimes|string|size:3|exists:currencies,code',
            'timezone' => 'sometimes|string|max:50|timezone:all',
            'locale' => 'sometimes|string|alpha|size:2',
            'preferences' => 'sometimes|array',
            'preferences.theme' => 'sometimes|in:light,dark,system',
            'preferences.compact_mode' => 'sometimes|boolean',
            'preferences.notifications_enabled' => 'sometimes|boolean',
            'preferences.push_notifications' => 'sometimes|boolean',
            'preferences.weekly_report' => 'sometimes|boolean',
            'preferences.monthly_report' => 'sometimes|boolean',
            'preferences.newsletter' => 'sometimes|boolean',
        ]);

        $user = $request->user();
        $data = $request->only(['currency_code', 'timezone', 'locale']);

        if ($request->has('preferences')) {
            $existingPrefs = $user->preferences ?? [];
            $data['preferences'] = array_merge($existingPrefs, $request->preferences);
        }

        $user->update($data);

        return response()->json([
            'message' => 'Préférences enregistrées.',
            'user' => $user->fresh(),
        ]);
    }

    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'new_password' => ['required', 'string', 'confirmed', PasswordRule::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Le mot de passe actuel est incorrect.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($validated['new_password']),
        ]);

        // Un changement de mot de passe doit invalider les sessions existantes :
        // c'est typiquement l'utilisateur qui la fait précisément parce qu'il
        // suspecte une compromission. On préserve uniquement le jeton courant.
        $currentTokenId = $request->user()->currentAccessToken()?->id;
        $user->tokens()->when($currentTokenId, fn ($query) => $query->whereKeyNot($currentTokenId))->delete();

        $this->audit->log(AuditService::PASSWORD_CHANGED, $user);

        return response()->json([
            'message' => 'Mot de passe mis à jour avec succès.',
        ]);
    }

    public function deleteAccount(Request $request)
    {
        // Une suppression de compte est irréversible : un jeton volé ne doit
        // pas suffire. On exige le mot de passe courant, comme pour un
        // changement de mot de passe.
        $validated = $request->validate([
            'password' => 'required|string',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['Le mot de passe est incorrect.'],
            ]);
        }

        $this->audit->log(AuditService::ACCOUNT_DELETED, $user);

        $user->tokens()->delete();
        $user->delete();

        return response()->json([
            'message' => 'Compte supprimé avec succès.',
        ]);
    }

    public function sessions(Request $request)
    {
        $currentTokenId = $request->user()->currentAccessToken()->id ?? null;

        $tokens = $request->user()->tokens()
            ->orderBy('last_used_at', 'desc')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'ip' => $token->ip ?? 'N/A',
                'user_agent' => $token->user_agent ?? 'N/A',
                'last_used_at' => $token->last_used_at?->diffForHumans() ?? 'Jamais',
                'created_at' => $token->created_at->diffForHumans(),
                'is_current' => $token->id === $currentTokenId,
            ]);

        return response()->json($tokens);
    }

    public function revokeSession(Request $request, string $id)
    {
        $token = $request->user()->tokens()->where('id', $id)->first();

        if (! $token) {
            return response()->json(['message' => 'Session introuvable.'], 404);
        }

        $token->delete();

        $this->audit->log(AuditService::SESSION_REVOKED, $request->user(), [
            'session_id' => $id,
        ]);

        return response()->json(['message' => 'Session révoquée.']);
    }

    public function enable2fa(Request $request)
    {
        // Sans ré-authentification, un jeton volé permettrait d'activer une 2FA
        // contrôlée par l'attaquant et de verrouiller la victime hors de son
        // compte. Le mot de passe courant est donc exigé avant de générer un
        // nouveau secret.
        $validated = $request->validate([
            'password' => 'required|string',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['Le mot de passe est incorrect.'],
            ]);
        }

        if ($user->two_factor_confirmed_at) {
            return response()->json(['message' => '2FA déjà activée.'], 400);
        }

        $otp = TOTP::create();
        $otp->setLabel($user->email);
        $otp->setIssuer(config('app.name'));
        $secret = $otp->getSecret();

        $user->update([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);

        return response()->json([
            'secret' => $secret,
            'qr_code_uri' => $otp->getProvisioningUri(),
            'recovery_codes' => null,
        ]);
    }

    public function verify2fa(Request $request)
    {
        $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();

        if (! $user->two_factor_secret) {
            return response()->json(['message' => '2FA non initialisée.'], 400);
        }

        $otp = TOTP::create($user->two_factor_secret);
        $window = null;

        if (! $otp->verify($request->code, null, 1)) {
            throw ValidationException::withMessages([
                'code' => ['Code invalide.'],
            ]);
        }

        $recoveryCodes = [];
        for ($i = 0; $i < 8; $i++) {
            $recoveryCodes[] = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        }

        $user->update([
            'two_factor_recovery_codes' => json_encode($recoveryCodes),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->audit->log(AuditService::TWO_FACTOR_ENABLED, $user);

        return response()->json([
            'message' => '2FA activée avec succès.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function disable2fa(Request $request)
    {
        // Désactiver la 2FA affaiblit durablement le compte : on exige à la
        // fois le facteur TOTP et le mot de passe courant.
        $validated = $request->validate([
            'password' => 'required|string',
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['Le mot de passe est incorrect.'],
            ]);
        }

        if (! $user->two_factor_secret) {
            return response()->json(['message' => '2FA non activée.'], 400);
        }

        $otp = TOTP::create($user->two_factor_secret);

        if (! $otp->verify($validated['code'], null, 1)) {
            throw ValidationException::withMessages([
                'code' => ['Code invalide.'],
            ]);
        }

        $user->update([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);

        $this->audit->log(AuditService::TWO_FACTOR_DISABLED, $user);

        return response()->json([
            'message' => '2FA désactivée.',
        ]);
    }

    public function updateAvatar(Request $request)
    {
        $request->validate([
            'avatar' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
        ]);

        $user = $request->user();

        // Disque configurable (`AVATAR_DISK`) : `public` en local, `s3` en
        // production pour ne pas dépendre du disque du serveur.
        $disk = Storage::disk(config('filesystems.avatar_disk'));

        // L'avatar est stocké sous forme d'URL publique. On n'efface que les
        // fichiers servis par notre disque : un avatar Google (URL externe)
        // n'est jamais touché.
        if ($user->avatar) {
            $base = rtrim($disk->url(''), '/').'/';

            if (str_starts_with($user->avatar, $base)) {
                $disk->delete(substr($user->avatar, strlen($base)));
            }
        }

        $path = $request->file('avatar')->store('avatars', config('filesystems.avatar_disk'));
        $user->update(['avatar' => $disk->url($path)]);

        return response()->json([
            'message' => 'Avatar mis à jour.',
            'user' => $user->fresh(),
        ]);
    }

    /**
     * Marque le tutoriel de configuration comme terminé (ou ignoré) : il ne
     * sera plus proposé. Les réglages eux-mêmes passent par les endpoints
     * habituels (préférences, comptes, catégories).
     */
    public function completeOnboarding(Request $request)
    {
        $user = $request->user();

        if ($user->onboarded_at === null) {
            $user->forceFill(['onboarded_at' => now()])->save();
        }

        return response()->json(['user' => $user->fresh()]);
    }

    public function twoFactorStatus(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'enabled' => ! is_null($user->two_factor_confirmed_at),
            'has_secret' => ! is_null($user->two_factor_secret),
            'confirmed_at' => $user->two_factor_confirmed_at,
        ]);
    }
}
