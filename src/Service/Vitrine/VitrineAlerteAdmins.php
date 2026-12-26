<?php

namespace App\Service\Vitrine;

use App\Entity\Lead;
use App\Entity\User;
use App\Service\Company\CompanySettingsProvider;
use App\Service\EmailService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Partie 5 (27/12/2026) : e-mail aux administrateurs actifs à chaque demande de la vitrine, en plus de la
 * notification. Réglable dans Paramètres (activé par défaut). Le message ne contient ni nom, ni téléphone,
 * ni e-mail du visiteur : seulement le code postal et un lien vers la demande (connexion obligatoire).
 * Simulé comme tout e-mail en démo et en mode simulation. Un échec d'envoi ne bloque jamais le visiteur.
 */
final class VitrineAlerteAdmins
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanySettingsProvider $company,
        private readonly EmailService $emails,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function envoyer(Lead $lead, bool $horsZone): int
    {
        if (!$this->company->get()->isVitrineEmailAdmins()) {
            return 0;
        }
        $url = $this->urls->generate('app_lead_show', ['id' => $lead->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
        $n = 0;
        foreach ($this->em->getRepository(User::class)->findBy(['active' => true]) as $u) {
            if (!\in_array('ROLE_ADMIN', $u->getRoles(), true)) {
                continue;
            }
            try {
                $this->emails->sendVitrineAlerte((string) $u->getEmail(), (string) $u->getFirstname(), (string) $lead->getCity(), $horsZone, $url);
                ++$n;
            } catch (\Throwable $e) {
                $this->logger->error('Vitrine : e-mail aux administrateurs non envoyé.', ['exception' => $e]);
            }
        }

        return $n;
    }
}
