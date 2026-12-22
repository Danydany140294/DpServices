<?php

namespace App\Service\Google;

/**
 * Point E27 : Google refuse le jeton de renouvellement (« invalid_grant ») :
 * accès retiré, mot de passe changé, jeton expiré (application en mode « test »
 * dans la console Google : 7 jours) ou trop ancien. Seule une reconnexion règle le problème.
 */
final class GoogleAuthRevokedException extends \RuntimeException
{
    public function __construct(string $detail = '')
    {
        parent::__construct('Connexion Google expirée ou retirée (invalid_grant)'.('' !== $detail ? ' : '.$detail : '').'. Reconnexion nécessaire.');
    }
}
