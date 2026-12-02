<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\DefaultCategories;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'google_id', 'phone', 'password', 'currency_code', 'timezone', 'locale', 'preferences', 'avatar', 'email_verified_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'])]
#[Hidden(['password', 'remember_token', 'google_id', 'two_factor_secret', 'two_factor_recovery_codes', 'role'])]
#[Appends(['is_admin'])]
class User extends Authenticatable implements MustVerifyEmail
{
    public const ROLE_USER = 'user';

    public const ROLE_ADMIN = 'admin';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    /**
     * Chaque compte reçoit ses propres catégories à la création, quel que
     * soit le chemin (inscription, Google, seed) : l'utilisateur peut ensuite
     * les modifier ou les supprimer librement.
     */
    protected static function booted(): void
    {
        static::created(function (User $user): void {
            DefaultCategories::provisionFor($user);
        });
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * Le tutoriel de configuration est proposé tant qu'il n'a été ni terminé
     * ni ignoré.
     */
    public function needsOnboarding(): bool
    {
        return $this->onboarded_at === null;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return ! is_null($this->two_factor_confirmed_at);
    }

    /**
     * Administrateur de la plateforme : seul rôle autorisé à modifier les
     * référentiels globaux partagés par tous les comptes.
     */
    public function isAdmin(): bool
    {
        if ($this->role === self::ROLE_ADMIN) {
            return true;
        }

        // Désigné par ADMIN_EMAILS : seulement une fois l'adresse vérifiée,
        // sinon quiconque s'inscrirait le premier avec cette adresse serait admin.
        return $this->email_verified_at !== null
            && in_array(strtolower((string) $this->email), (array) config('auth.admin_emails', []), true);
    }

    /**
     * Exposé à l'interface (le rôle lui-même reste masqué) pour afficher
     * l'espace d'administration ; l'API vérifie le rôle à chaque requête.
     */
    public function getIsAdminAttribute(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
            // Le secret TOTP permet de générer tous les codes : il doit être
            // chiffré au repos, comme les codes de récupération.
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'onboarded_at' => 'datetime',
        ];
    }
}
