<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Helpers\UserAgentParser;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OAuthHandoffService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

class SocialAuthController extends Controller
{
    /**
     * Fournisseurs explicitement autorisés.
     *
     * `{provider}` est un paramètre de route : sans cette liste, la valeur
     * arrivait telle quelle à Socialite, qui choisit la classe de pilote en
     * fonction de la clé de configuration.
     */
    private const ALLOWED_PROVIDERS = ['google'];

    /**
     * Applications natives (Android, macOS) : la connexion s'ouvre dans le
     * navigateur du système et revient par le lien profond `fintrack://`.
     */
    private const NATIVE_PLATFORMS = ['android', 'desktop'];

    /** Défi PKCE S256 : 43 caractères base64url. */
    private const PKCE_CHALLENGE_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public function __construct(
        protected OAuthHandoffService $handoff,
    ) {}

    public function redirect(Request $request, string $provider)
    {
        $this->guardProvider($provider);

        // `stateless()` est conservé car l'API est sans session. Socialite ne
        // vérifie donc pas le `state` lui-même : on le génère, on le stocke
        // côté serveur et on le lie au navigateur par un cookie HttpOnly.
        // Sans ce lien, un attaquant pouvait capturer un callback valide et le
        // faire ouvrir à la victime (login CSRF).
        $state = Str::random(64);

        // Application native : le code de passerelle reviendra par un lien
        // profond qu'une autre application pourrait déclarer. Il est donc lié
        // à un défi PKCE dont seule l'appli d'origine connaît le vérificateur.
        $challenge = null;

        if (in_array($request->query('platform'), self::NATIVE_PLATFORMS, true)) {
            $challenge = (string) $request->query('code_challenge', '');

            abort_unless(preg_match(self::PKCE_CHALLENGE_PATTERN, $challenge) === 1, 422, 'code_challenge invalide.');
        }

        // Le fournisseur est mémorisé avec l'état : un état émis pour Google ne
        // peut pas être rejoué sur un autre fournisseur si la liste s'agrandit.
        Cache::put($this->stateKey($state), [
            'provider' => $provider,
            'code_challenge' => $challenge,
        ], 300);

        $socialiteResponse = Socialite::driver($provider)
            ->stateless()
            ->with(['state' => $state])
            ->redirect();

        return redirect()
            ->away($socialiteResponse->getTargetUrl())
            ->withCookie(cookie(
                $this->stateCookieName($provider),
                $state,
                5,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax',
            ));
    }

    public function callback(Request $request, string $provider)
    {
        $this->guardProvider($provider);

        $state = (string) $request->query('state', '');
        $cookieState = (string) $request->cookie($this->stateCookieName($provider), '');

        if ($state === '' || $cookieState === '' || ! hash_equals($cookieState, $state)) {
            return $this->errorRedirect('invalid_state', $provider);
        }

        $entry = Cache::pull($this->stateKey($state));

        // Ancien format (fournisseur seul), encore possible juste après un déploiement.
        if (is_string($entry)) {
            $entry = ['provider' => $entry, 'code_challenge' => null];
        }

        if (! is_array($entry) || ($entry['provider'] ?? null) !== $provider) {
            return $this->errorRedirect('invalid_state', $provider);
        }

        $challenge = $entry['code_challenge'] ?? null;

        try {
            $socialUser = Socialite::driver($provider)->stateless()->user();
        } catch (\Throwable $e) {
            report($e);

            return $this->errorRedirect('oauth_failed', $provider, $challenge);
        }

        $email = $socialUser->getEmail();

        if (! is_string($email) || $email === '') {
            return $this->errorRedirect('email_missing', $provider, $challenge);
        }

        // Google indique si l'adresse a été vérifiée. Sans ce contrôle, un
        // fournisseur (ou un compte) pourrait présenter l'adresse d'autrui.
        $raw = $socialUser->getRaw();
        $emailVerified = filter_var(
            $raw['email_verified'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );

        if (! $emailVerified) {
            return $this->errorRedirect('email_unverified', $provider, $challenge);
        }

        try {
            $user = $this->resolveUser($socialUser, $email);
        } catch (ValidationException) {
            // Le callback est ouvert dans un navigateur : on renvoie vers le
            // frontend avec un code d'erreur plutôt qu'une réponse JSON brute.
            return $this->errorRedirect('account_link_required', $provider, $challenge);
        }

        // Ne pas purger les sessions ici : auparavant chaque connexion Google
        // déconnectait l'utilisateur de tous ses autres appareils. La révocation
        // reste une action explicite (logout, changement de mot de passe).
        return redirect()
            ->away($this->callbackUrl($challenge).'?code='.$this->handoff->issue($user, $challenge))
            ->withoutCookie($this->stateCookieName($provider));
    }

    /**
     * Échange le code de passerelle contre un jeton d'accès.
     *
     * Appelée en POST par le frontend : le code n'apparaît donc jamais dans un
     * journal d'accès serveur.
     */
    public function exchange(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|size:64',
            'code_verifier' => ['nullable', 'string', 'min:43', 'max:128', 'regex:/^[A-Za-z0-9._~-]+$/'],
        ]);

        $user = $this->handoff->redeem($validated['code'], $validated['code_verifier'] ?? null);

        if ($user === null) {
            return response()->json([
                'message' => 'Code de connexion invalide ou expiré.',
            ], 401);
        }

        $deviceName = UserAgentParser::deviceName($request->userAgent());

        $token = $user->createToken(
            $deviceName,
            ['*'],
            now()->addMinutes((int) config('sanctum.expiration', 60 * 24 * 30)),
        );

        $user->tokens()->latest()->first()?->update([
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'access_token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    private function resolveUser($socialUser, string $email): User
    {
        $user = User::where('email', $email)->first();

        if ($user === null) {
            return User::create([
                'name' => $socialUser->getName() ?? $socialUser->getNickname() ?? 'Utilisateur',
                'email' => $email,
                'google_id' => $socialUser->getId(),
                'avatar' => $socialUser->getAvatar(),
                'password' => Hash::make(Str::password(32)),
                'email_verified_at' => now(),
                'currency_code' => 'EUR',
                'timezone' => 'UTC',
                'locale' => 'fr',
                'preferences' => [
                    'theme' => 'light',
                    'compact_mode' => false,
                    'notifications_enabled' => true,
                    'weekly_report' => false,
                    'monthly_report' => true,
                ],
            ]);
        }

        // L'identifiant distant n'est enregistré que s'il est réellement
        // inoccupé : l'écraser rattacherait un compte à un fournisseur
        // arbitraire présentant la même adresse.
        if ($user->google_id !== null && $user->google_id !== $socialUser->getId()) {
            throw ValidationException::withMessages([
                'email' => ['Cette adresse est déjà associée à un autre compte Google.'],
            ]);
        }

        // Ne jamais rattacher automatiquement un compte mot de passe non
        // vérifié à un fournisseur qui présente la même adresse : un attaquant
        // pourrait pré-enregistrer l'adresse de la victime puis attendre qu'elle
        // se connecte avec Google. L'association doit passer par une
        // authentification par mot de passe (ou une vérification d'email).
        if ($user->google_id === null && $user->email_verified_at === null) {
            throw ValidationException::withMessages([
                'email' => [
                    'Un compte existe déjà avec cette adresse. Connectez-vous avec votre mot de passe pour associer Google.',
                ],
            ]);
        }

        $patch = ['avatar' => $socialUser->getAvatar()];

        if ($user->google_id === null) {
            $patch['google_id'] = $socialUser->getId();
        }

        // Le fournisseur vient de confirmer l'adresse : un compte déjà associé
        // à ce fournisseur peut donc être marqué comme vérifié.
        if ($user->email_verified_at === null) {
            $patch['email_verified_at'] = now();
        }

        $user->update($patch);

        return $user;
    }

    private function stateKey(string $state): string
    {
        return 'oauth_state:'.$state;
    }

    private function stateCookieName(string $provider): string
    {
        return 'oauth_state_'.$provider;
    }

    private function errorRedirect(string $code, string $provider, ?string $challenge = null): RedirectResponse
    {
        return redirect()
            ->away($this->callbackUrl($challenge).'?error='.$code)
            ->withoutCookie($this->stateCookieName($provider));
    }

    /**
     * Retour vers le frontend web, ou vers l'application native (lien profond)
     * quand la connexion a été lancée avec un défi PKCE.
     */
    private function callbackUrl(?string $challenge): string
    {
        if ($challenge !== null) {
            return (string) config('app.mobile_callback_url', 'fintrack://auth/callback');
        }

        return $this->frontendUrl().'/auth/callback';
    }

    private function guardProvider(string $provider): void
    {
        abort_unless(in_array($provider, self::ALLOWED_PROVIDERS, true), 404);
    }

    private function frontendUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/');
    }
}
