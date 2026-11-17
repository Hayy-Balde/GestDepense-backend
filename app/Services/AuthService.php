<?php

namespace App\Services;

use App\Exceptions\EmailDeliveryException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function registerUser(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'currency_code' => $data['currency_code'] ?? 'EUR',
                'timezone' => $data['timezone'] ?? 'UTC',
                'locale' => $data['locale'] ?? 'fr',
                'preferences' => [
                    'theme' => 'light',
                    'compact_mode' => false,
                    'notifications_enabled' => true,
                    'weekly_report' => false,
                    'monthly_report' => true,
                ],
            ]);

            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                report($e);

                // Sans email de vérification, le compte resterait inutilisable
                // et son adresse empêcherait une nouvelle inscription. On
                // annule donc tout : l'utilisateur peut réessayer proprement.
                throw new EmailDeliveryException(
                    "L'email de vérification n'a pas pu être envoyé. Veuillez réessayer dans quelques instants.",
                    previous: $e,
                );
            }

            return $user;
        });
    }

    public function authenticate(string $email, string $password): User
    {
        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Les identifiants fournis sont incorrects.'],
            ]);
        }

        return $user;
    }
}
