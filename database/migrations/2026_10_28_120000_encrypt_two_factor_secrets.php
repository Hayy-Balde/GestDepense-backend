<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Chiffre les secrets 2FA déjà présents en base.
 *
 * Les colonnes `two_factor_secret` et `two_factor_recovery_codes` étaient
 * stockées en clair. Le modèle applique désormais les casts `encrypted`, mais
 * les lignes existantes doivent être converties avant que l'application ne les
 * relise (sinon le cast tenterait de déchiffrer du texte clair).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->transform(fn (string $value): string => Crypt::encryptString($value));
    }

    public function down(): void
    {
        $this->transform(function (string $value): string {
            try {
                return Crypt::decryptString($value);
            } catch (\Throwable) {
                // Valeur chiffrée avec une autre clé : on la laisse telle
                // quelle pour ne pas perdre la donnée.
                return $value;
            }
        }, onlyEncrypted: true);
    }

    private function transform(callable $callback, bool $onlyEncrypted = false): void
    {
        $columns = ['two_factor_secret', 'two_factor_recovery_codes'];

        DB::table('users')
            ->where(function ($query) use ($columns) {
                foreach ($columns as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->orderBy('id')
            ->get()
            ->each(function (object $user) use ($columns, $callback, $onlyEncrypted): void {
                $updates = [];

                foreach ($columns as $column) {
                    $value = $user->{$column} ?? null;

                    if ($value === null || $value === '') {
                        continue;
                    }

                    if ($this->isEncrypted((string) $value) !== $onlyEncrypted) {
                        continue;
                    }

                    $updates[$column] = $callback((string) $value);
                }

                if ($updates !== []) {
                    DB::table('users')->where('id', $user->id)->update($updates);
                }
            });
    }

    /**
     * Les charges utiles de Laravel sont du JSON encodé en base64 et commencent
     * toujours par `eyJpdiI` ({"iv":...). Cela permet de rendre la migration
     * idempotente.
     */
    private function isEncrypted(string $value): bool
    {
        return str_starts_with($value, 'eyJpdiI');
    }
};
