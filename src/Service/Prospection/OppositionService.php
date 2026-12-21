<?php

namespace App\Service\Prospection;

use App\Entity\Lead;
use App\Entity\ProspectOpposition;
use App\Repository\ProspectOppositionRepository;
use App\Service\ActivityLogService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Inscription sur la liste d'opposition (lien de désinscription ou bouton
 * « ne plus contacter »). Idempotent.
 */
class OppositionService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProspectOppositionRepository $oppositions,
        private readonly ActivityLogService $journal,
    ) {
    }

    public function opposeLead(Lead $lead, string $source): void
    {
        $lead->setDoNotContact(true);
        $this->opposeHashes(ProspectionSender::emailHash($lead->getEmail()), ProspectionSender::phoneHash($lead->getPhone()), $source);
        $this->journal->log('Opposition à la prospection', sprintf('%s (%s)', $lead->getCompanyName(), $source));
    }

    public function opposeHashes(?string $emailHash, ?string $phoneHash, string $source): void
    {
        foreach ([ProspectOpposition::KIND_EMAIL => $emailHash, ProspectOpposition::KIND_PHONE => $phoneHash] as $kind => $hash) {
            if (null !== $hash && null === $this->oppositions->findOneBy(['valueHash' => $hash])) {
                $this->em->persist(new ProspectOpposition($hash, $kind, $source));
            }
        }
        $this->em->flush();
    }

    public function isOpposed(?string $email, ?string $phone): bool
    {
        return $this->oppositions->anyOf([ProspectionSender::emailHash($email), ProspectionSender::phoneHash($phone)]);
    }
}
