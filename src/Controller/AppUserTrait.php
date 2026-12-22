<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Utilisateur connecté, typé App\Entity\User (403 sinon). */
trait AppUserTrait
{
    private function appUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Connexion requise.');
        }

        return $user;
    }
}
