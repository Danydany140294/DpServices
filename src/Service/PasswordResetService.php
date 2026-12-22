<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Partie 2 b : « mot de passe oublié ».
 *  - lien à usage unique, valable VALIDITY_MINUTES ; seule l'empreinte SHA-256 est stockée ;
 *  - même réponse que le compte existe ou non (l'appelant affiche toujours le même message) ;
 *  - au plus 5 demandes par IP par 15 min et 3 par adresse par heure : au-delà,
 *    rien n'est envoyé, sans que la réponse change.
 */
class PasswordResetService
{
    public const VALIDITY_MINUTES = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly UrlGeneratorInterface $urls,
        private readonly EmailService $emails,
        private readonly ActivityLogService $journal,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'limiter.password_reset_ip')]
        private readonly RateLimiterFactory $byIp,
        #[Autowire(service: 'limiter.password_reset_email')]
        private readonly RateLimiterFactory $byEmail,
    ) {
    }

    /** Traite une demande. Ne dit jamais à l'appelant si un e-mail est parti. */
    public function request(string $email, string $ip): void
    {
        $email = mb_strtolower(trim($email));
        $ipOk = $this->byIp->create($ip)->consume()->isAccepted();
        // Clé = empreinte : l'adresse saisie n'est pas gardée en clair dans le cache.
        $emailOk = $this->byEmail->create(hash('sha256', $email))->consume()->isAccepted();
        if (!$ipOk || !$emailOk || '' === $email || mb_strlen($email) > 180) {
            $this->logger->notice('Demande de réinitialisation ignorée (limite ou adresse invalide).');

            return;
        }

        $user = $this->users->findOneBy(['email' => $email]);
        if (!$user instanceof User || !$user->isActive()) {
            return;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $user->setPasswordResetTokenHash(hash('sha256', $token));
        $user->setPasswordResetExpiresAt(new \DateTimeImmutable('+'.self::VALIDITY_MINUTES.' minutes'));
        $this->em->flush();

        $url = $this->urls->generate('app_reset_password', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        try {
            $this->emails->sendPasswordResetLink((string) $user->getEmail(), (string) $user->getFirstname(), $url, self::VALIDITY_MINUTES);
        } catch (\Throwable $e) {
            // Même réponse pour l'utilisateur ; la panne est visible dans les journaux.
            $this->logger->error('Envoi du lien de réinitialisation impossible.', ['error' => $e::class]);
        }
        $this->journal->log('Lien de réinitialisation du mot de passe envoyé', (string) $user->getEmail());
    }

    public function findUserByToken(string $token): ?User
    {
        if ('' === $token || strlen($token) > 100) {
            return null;
        }
        $user = $this->users->findOneBy(['passwordResetTokenHash' => hash('sha256', $token)]);
        if (null === $user || !$user->isActive()) {
            return null;
        }
        $expires = $user->getPasswordResetExpiresAt();
        if (null === $expires || $expires < new \DateTimeImmutable()) {
            return null;
        }

        return $user;
    }

    public function reset(User $user, string $plainPassword): void
    {
        $user->setPassword($this->hasher->hashPassword($user, $plainPassword));
        $user->setPasswordResetTokenHash(null);
        $user->setPasswordResetExpiresAt(null);
        // Un lien d'activation encore valable ne doit plus servir après ce choix.
        $user->setActivationTokenHash(null);
        $user->setActivationTokenExpiresAt(null);
        $this->em->flush();
        $this->journal->log('Mot de passe réinitialisé', (string) $user->getEmail());
    }
}
