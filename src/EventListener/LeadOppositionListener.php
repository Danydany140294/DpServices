<?php

namespace App\EventListener;

use App\Entity\Lead;
use App\Service\Prospection\OppositionService;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * Décision 5 : un prospect recréé ou réimporté alors que son e-mail ou son
 * téléphone est sur la liste d'opposition est aussitôt marqué « ne plus
 * contacter ». (L'envoi revérifie de toute façon la liste à chaque fois.).
 */
#[AsEntityListener(event: Events::prePersist, method: 'prePersist', entity: Lead::class)]
final class LeadOppositionListener
{
    public function __construct(private readonly OppositionService $opposition)
    {
    }

    public function prePersist(Lead $lead): void
    {
        if (!$lead->isDoNotContact() && $this->opposition->isOpposed($lead->getEmail(), $lead->getPhone())) {
            $lead->setDoNotContact(true);
        }
    }
}
