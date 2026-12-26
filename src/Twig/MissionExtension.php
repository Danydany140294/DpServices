<?php

namespace App\Twig;

use App\Entity\CleaningRequest;
use App\Service\Color\ReadableTextColor;
use App\Service\Mission\MissionWorkflow;
use App\Service\Mission\OwnerCancellationPolicy;
use App\Service\Time\LocalTime;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Affichage des missions : libellé français d'un statut (défini une seule fois
 * dans CleaningRequest::STATUS_LABELS), date en français, actions permises à
 * l'utilisateur connecté (règles de MissionWorkflow).
 */
final class MissionExtension extends AbstractExtension
{
    public function __construct(
        private readonly MissionWorkflow $workflow,
        private readonly Security $security,
        private readonly LocalTime $localTime,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('mission_status', CleaningRequest::statusLabel(...)),
            new TwigFilter('mission_status_agent', CleaningRequest::agentStatusLabel(...)),
            new TwigFilter('mission_status_proprio', CleaningRequest::ownerStatusLabel(...)),
            new TwigFilter('text_on', ReadableTextColor::on(...)),
            new TwigFilter('date_fr', $this->dateFr(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('mission_can', fn (string $action, CleaningRequest $m) => $this->workflow->can($action, $m, $this->security->getUser())),
            new TwigFunction('mission_action_label', MissionWorkflow::label(...)),
            new TwigFunction('mission_owner_cancel_too_late', fn (CleaningRequest $m) => $this->workflow->ownerCancelTooLate($m, $this->security->getUser())),
            // Lot 2 (fuseaux) : « (heure de La Réunion) » après une heure de mission hors métropole, rien pour Paris.
            // LOT 6 : « soit 11:00 à votre heure » (ou null) pour la personne connectée, décalage calculé à la date de la mission.
            new TwigFunction('mission_autre_heure', function (CleaningRequest $m): ?string {
                $at = $this->localTime->scheduledAt($m);
                $u = $this->security->getUser();

                return null === $at || null === $m->getScheduledTime() ? null : \App\Service\Time\MissionTime::pourLecteur($at, $this->localTime->zoneForUser($u instanceof \App\Entity\User ? $u : null))['autre'];
            }),
            new TwigFunction('mission_zone_suffix', fn (CleaningRequest $m) => LocalTime::zoneSuffix($this->localTime->zoneForMission($m))),
            // Heure limite d'annulation en ligne par le propriétaire, dans le fuseau du logement.
            new TwigFunction('mission_cancel_deadline', fn (CleaningRequest $m) => $this->localTime->scheduledAt($m)?->modify(sprintf('-%d hours', OwnerCancellationPolicy::MIN_HOURS))),
            // Statuts proposés dans les filtres (sans l'ancien statut technique).
            new TwigFunction('mission_status_labels', fn () => array_diff_key(CleaningRequest::STATUS_LABELS, [CleaningRequest::STATUS_PENDING_MODIFICATION => true])),
        ];
    }

    /** « mardi 12 janvier » (année ajoutée si différente de l'année en cours). */
    public function dateFr(?\DateTimeInterface $date): string
    {
        if (null === $date) {
            return '';
        }
        $pattern = $date->format('Y') === date('Y') ? 'EEEE d MMMM' : 'EEEE d MMMM y';

        return (string) (new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, $pattern))->format($date);
    }
}
