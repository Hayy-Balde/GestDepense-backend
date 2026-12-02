<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Données de référence dont l'application a besoin pour fonctionner :
 * devises, types de compte, moyens de paiement, cycles de facturation,
 * types de dette et taux de change indicatifs.
 *
 * Idempotent et sans écrasement : seules les entrées absentes sont créées,
 * les modifications faites depuis l'administration sont conservées. Lancé à
 * chaque démarrage en production (start.sh). Les catégories, elles, sont
 * propres à chaque utilisateur et créées à son inscription.
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ConfigSeeder::class,
            ExchangeRateSeeder::class,
        ]);
    }
}
