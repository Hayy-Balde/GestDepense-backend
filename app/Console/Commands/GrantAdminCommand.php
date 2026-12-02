<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class GrantAdminCommand extends Command
{
    protected $signature = 'admin:grant {email : Adresse du compte} {--revoke : Retire le rôle administrateur}';

    protected $description = 'Donne (ou retire avec --revoke) le rôle administrateur à un compte existant';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            $this->error("Aucun compte avec l'adresse {$email}.");

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');
        // `role` n'est volontairement pas assignable en masse.
        $user->forceFill(['role' => $revoke ? User::ROLE_USER : User::ROLE_ADMIN])->save();

        $this->info($revoke
            ? "{$user->email} n'est plus administrateur."
            : "{$user->email} est maintenant administrateur.");

        if ($revoke && $user->isAdmin()) {
            $this->warn("L'adresse figure encore dans ADMIN_EMAILS : elle reste administrateur tant qu'elle y est.");
        }

        return self::SUCCESS;
    }
}
