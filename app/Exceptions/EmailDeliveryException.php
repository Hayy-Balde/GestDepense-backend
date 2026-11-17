<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * L'inscription n'a pas pu aboutir parce que l'email de vérification n'a pas pu
 * être envoyé (SMTP indisponible, configuration invalide, ...).
 *
 * L'inscription est annulée pour ne pas laisser un compte inutilisable dont
 * l'adresse bloquerait une nouvelle tentative.
 */
class EmailDeliveryException extends RuntimeException {}
