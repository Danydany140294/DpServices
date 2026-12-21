<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Décision 7 : un compte reçoit un lien d'activation à usage unique, valable
 * 48 h, au lieu d'un mot de passe. Seule l'empreinte SHA-256 du jeton est
 * stockée : une fuite de la base ne permet pas d'activer un compte.
 */
class AccountActivationService
{
    public const VALIDITY = '+48 hours';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly UrlGeneratorInterface $urls,
        private readonly EmailService $emails,
        private readonly ActivityLogService $journal,
    ) {
    }

    /**
     * Crée (ou remplace) le jeton du compte et retourne le jeton en clair.
     * L'appelant est responsable du flush.
     */
    public function createToken(User $user): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $user->setActivationTokenHash(hash('sha256', $token));
        $user->setActivationTokenExpiresAt(new \DateTimeImmutable(self::VALIDITY));

        // Tant que le compte n'est pas activé, aucun mot de passe connu de qui que ce soit.
        if (null === $user->getPassword() || '' === $user->getPassword()) {
            $user->setPassword($this->hasher->hashPassword($user, bin2hex(random_bytes(32))));
        }

        return $token;
    }

    /**
     * Crée un jeton, enregistre et envoie le lien par e-mail.
     */
    public function sendActivationLink(User $user): void
    {
        $token = $this->createToken($user);
        $this->em->flush();

        $url = $this->urls->generate('app_activation', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        $this->emails->sendActivationLink((string) $user->getEmail(), (string) $user->getFirstname(), $url, $user->getActivationTokenExpiresAt());
        $this->journal->log('Lien d\'activation envoyé', (string) $user->getEmail());
    }

    public function findUserByToken(string $token): ?User
    {
        if ('' === $token || strlen($token) > 100) {
            return null;
        }
        $user = $this->users->findOneBy(['activationTokenHash' => hash('sha256', $token)]);
        if (null === $user || !$user->isActive()) {
            return null;
        }
        $expires = $user->getActivationTokenExpiresAt();
        if (null === $expires || $expires < new \DateTimeImmutable()) {
            return null;
        }

        return $user;
    }

    public function activate(User $user, string $plainPassword): void
    {
        $user->setPassword($this->hasher->hashPassword($user, $plainPassword));
        $user->setActivationTokenHash(null);
        $user->setActivationTokenExpiresAt(null);
        $this->em->flush();
        $this->journal->log('Compte activé', (string) $user->getEmail());
    }
}
