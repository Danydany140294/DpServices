<?php

namespace App\Service\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ProspectionSend;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Prospection\OppositionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SUITE B11 : données personnelles des prospects (RGPD).
 *  - Origine : chaque fiche dit d'où viennent ses données (source + date d'entrée), aussi dans l'export.
 *  - Export : tout ce qui est gardé sur un prospect, en JSON lisible.
 *  - Effacement : la fiche et ses échanges sont supprimés ; un prospect qui a des devis est anonymisé à la place
 *    (les devis sont des pièces commerciales à garder), sans plus aucune coordonnée. Avec l'opposition
 *    définitive, l'empreinte de l'e-mail et du téléphone est gardée : il ne sera jamais recontacté, même réimporté.
 *  - Conservation : durée réglable (Paramètres), DÉSACTIVÉE par défaut ; simulation d'abord, rien n'est effacé
 *    tant que l'administrateur ne l'applique pas lui-même.
 */
final class DonneesProspects
{
    /** Statuts jamais effacés par la conservation : clients, et demandes en cours d'échange. */
    private const GARDES = ['CLIENT', 'DISCUSSION', 'QUOTE_SENT'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OppositionService $opposition,
        private readonly ActivityLogService $journal,
        private readonly CompanySettingsProvider $company,
    ) {
    }

    public static function origine(Lead $lead): string
    {
        return sprintf('%s, entré le %s', ChiffresAcquisition::libelleSource($lead->getSource()), $lead->getCreatedAt()?->format('d/m/Y') ?? 'date inconnue');
    }

    /** @return array<string, mixed> */
    public function exporter(Lead $lead): array
    {
        $activites = $this->em->getRepository(LeadActivity::class)->findBy(['lead' => $lead], ['activityDate' => 'ASC']);
        $devis = $this->em->getRepository(Devis::class)->findBy(['lead' => $lead], ['createdAt' => 'ASC']);
        $envois = $this->em->getRepository(ProspectionSend::class)->findBy(['lead' => $lead], ['createdAt' => 'ASC']);
        $this->journal->log('Export des données d\'un prospect', (string) $lead->getCompanyName(), 'Prospect n° '.$lead->getId());

        return [
            'exporte_le' => (new \DateTimeImmutable())->format('d/m/Y H:i'),
            'origine' => self::origine($lead),
            'fiche' => [
                'entreprise' => $lead->getCompanyName(), 'contact' => $lead->getContactName(), 'email' => $lead->getEmail(), 'telephone' => $lead->getPhone(),
                'ville' => $lead->getCity(), 'site' => $lead->getWebsite(), 'type' => $lead->getProspectType(), 'statut' => $lead->getStatus(),
                'note_google' => $lead->getGoogleRating(), 'avis_google' => $lead->getGoogleReviews(), 'notes' => $lead->getNotes(),
                'ne_plus_contacter' => $lead->isDoNotContact(), 'prochaine_action' => $lead->getNextAction(), 'raison_perte' => $lead->getLostReason(),
            ],
            'echanges' => array_map(static fn (LeadActivity $a) => ['date' => $a->getActivityDate()?->format('d/m/Y H:i'), 'type' => $a->getType(), 'resultat' => $a->getResult(), 'note' => $a->getNote()], $activites),
            'devis' => array_map(static fn (Devis $d) => ['numero' => $d->getNumeroAffiche(), 'statut' => $d->getStatus(), 'total' => $d->getTotal(), 'cree_le' => $d->getCreatedAt()?->format('d/m/Y')], $devis),
            'envois' => array_map(static fn (ProspectionSend $s) => ['date' => $s->getCreatedAt()->format('d/m/Y H:i'), 'canal' => $s->getChannel(), 'statut' => $s->getStatus(), 'objet' => $s->getSubject()], $envois),
        ];
    }

    /** @return string « supprimé » ou « anonymisé » */
    public function effacer(Lead $lead, bool $oppositionDefinitive): string
    {
        $id = (int) $lead->getId();
        if ($oppositionDefinitive) {
            $this->opposition->opposeLead($lead, 'effacement RGPD');
        }
        $aDesDevis = (int) $this->em->createQuery('SELECT COUNT(d.id) FROM '.Devis::class.' d WHERE d.lead = :l')->setParameter('l', $lead)->getSingleScalarResult() > 0;
        if ($aDesDevis) {
            $this->em->createQuery('DELETE FROM '.LeadActivity::class.' a WHERE a.lead = :l')->setParameter('l', $lead)->execute();
            $this->em->refresh($lead);
            $lead->setCompanyName('Prospect effacé n° '.$id)->setContactName(null)->setEmail(null)->setPhone(null)->setWebsite(null)
                ->setNotes(null)->setNextFollowUp(null)->setNextAction(null)->setLostReason(null)->setDoNotContact(true)->setGoogleRating(null)->setGoogleReviews(null);
            $resultat = 'anonymisé';
        } else {
            $this->em->remove($lead);
            $resultat = 'supprimé';
        }
        $this->em->flush();
        // Le journal ne garde ni le nom ni les coordonnées : seulement le numéro.
        $this->journal->log('Effacement des données d\'un prospect', sprintf('Prospect n° %d %s%s', $id, $resultat, $oppositionDefinitive ? ', opposition définitive gardée' : ''));

        return $resultat;
    }

    public function dureeConservationMois(): ?int
    {
        $v = $this->company->get()->getProspectConservationMois();

        return null !== $v && $v > 0 ? $v : null;
    }

    /**
     * Prospects qui seraient effacés : sans échange ni modification depuis la durée réglée, jamais clients,
     * sans échange en cours. Vide si la conservation est désactivée.
     *
     * @return list<array{id: int, nom: string, statut: string, entre_le: string, dernier_echange: ?string}>
     */
    public function simulerConservation(?int $mois = null): array
    {
        $mois ??= $this->dureeConservationMois();
        if (null === $mois) {
            return [];
        }
        $limite = new \DateTimeImmutable('-'.$mois.' months');
        $lignes = $this->em->createQuery('SELECT l.id, l.companyName, l.status, l.createdAt, MAX(a.activityDate) AS dernier FROM '.Lead::class.' l LEFT JOIN l.leadActivities a
            WHERE l.status NOT IN (:gardes) AND l.createdAt < :limite GROUP BY l.id, l.companyName, l.status, l.createdAt
            HAVING MAX(a.activityDate) IS NULL OR MAX(a.activityDate) < :limite ORDER BY l.id')
            ->setParameter('gardes', self::GARDES)->setParameter('limite', $limite)->getArrayResult();

        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'nom' => (string) $r['companyName'], 'statut' => (string) $r['status'],
            'entre_le' => $r['createdAt']->format('d/m/Y'), 'dernier_echange' => null !== $r['dernier'] ? (new \DateTimeImmutable((string) (is_object($r['dernier']) ? $r['dernier']->format('c') : $r['dernier'])))->format('d/m/Y') : null], $lignes);
    }

    /** Applique la conservation (effacement réel). Refusé si elle est désactivée. */
    public function appliquerConservation(): int
    {
        if (null === $this->dureeConservationMois()) {
            throw new \DomainException('La durée de conservation des prospects est désactivée (Paramètres) : rien n\'est effacé.');
        }
        $n = 0;
        foreach ($this->simulerConservation() as $c) {
            $lead = $this->em->find(Lead::class, $c['id']);
            if ($lead instanceof Lead) {
                // Opposition gardée : un prospect effacé pour ancienneté n'est pas recontacté par erreur s'il revient par un import.
                $this->effacer($lead, $lead->isDoNotContact());
                ++$n;
            }
        }
        $this->journal->log('Conservation des prospects appliquée', $n.' prospect(s) effacé(s) ou anonymisé(s)');

        return $n;
    }
}
