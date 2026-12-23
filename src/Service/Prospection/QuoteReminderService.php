<?php

namespace App\Service\Prospection;

use App\Entity\CompanySettings;
use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\ProspectionSend;
use App\Repository\ProspectOppositionRepository;
use App\Service\Company\CompanySettingsProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Session 4, point A2 : relances automatiques des devis envoyés sans réponse.
 *
 * Deux relances au plus (par défaut 7 et 14 jours après l'envoi, réglables).
 * Elles passent par ProspectionSender (plafond quotidien, simulation, opposition,
 * journal ProspectionSend « quote_reminder »). Elles s'arrêtent dès que le devis
 * n'est plus « envoyé », que le prospect s'est désinscrit, est « ne plus
 * contacter » ou est devenu client. Particulier ou type inconnu : aucun envoi,
 * le prospect passe « À relancer » pour que l'utilisateur décide.
 */
final class QuoteReminderService
{
    public const ORIGIN = 'relance'; // colonne de 10 caractères
    public const MAX = 2;

    public const OUTCOME_SENT = 'sent';
    public const OUTCOME_STOPPED = 'stopped';
    public const OUTCOME_MANUAL = 'manual';
    public const OUTCOME_POSTPONED = 'postponed';
    public const OUTCOME_NOT_DUE = 'not_due';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanySettingsProvider $company,
        private readonly ProspectionSender $sender,
        private readonly ProspectOppositionRepository $oppositions,
    ) {
    }

    /** @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} dates prévues des deux relances */
    public function plannedDates(Devis $devis, ?CompanySettings $settings = null): array
    {
        $settings ??= $this->company->get();
        $sent = $devis->getSentAt();
        if (null === $sent) {
            return [null, null];
        }
        $day = $sent->setTime(0, 0);

        return [
            $day->modify('+'.$settings->getQuoteReminderFirstDays().' days'),
            $day->modify('+'.$settings->getQuoteReminderSecondDays().' days'),
        ];
    }

    /** @return list<Devis> devis envoyés dont les relances ne sont ni terminées ni arrêtées */
    public function candidates(): array
    {
        return $this->em->getRepository(Devis::class)->createQueryBuilder('d')
            ->where('d.status = :s')->andWhere('d.sentAt IS NOT NULL')
            ->andWhere('d.reminderStoppedAt IS NULL')->andWhere('d.reminderCount < :max')
            ->setParameter('s', 'envoye')->setParameter('max', self::MAX)
            ->orderBy('d.sentAt', 'ASC')->getQuery()->getResult();
    }

    public function process(Devis $devis, \DateTimeImmutable $now): string
    {
        if ('envoye' !== $devis->getStatus() || null !== $devis->getReminderStoppedAt() || $devis->getReminderCount() >= self::MAX) {
            return self::OUTCOME_NOT_DUE;
        }
        $settings = $this->company->get();
        [$first, $second] = $this->plannedDates($devis, $settings);
        $due = 0 === $devis->getReminderCount() ? $first : $second;
        // La seconde relance garde l'écart prévu après la première (cas d'une activation tardive).
        if (null !== $due && null !== $devis->getFirstReminderAt() && 1 === $devis->getReminderCount()) {
            $gap = max(1, $settings->getQuoteReminderSecondDays() - $settings->getQuoteReminderFirstDays());
            $due = max($due, $devis->getFirstReminderAt()->setTime(0, 0)->modify('+'.$gap.' days'));
        }        $last = $devis->getSecondReminderAt() ?? $devis->getFirstReminderAt();
        if (null === $due || $due > $now || (null !== $last && $last->format('Y-m-d') === $now->format('Y-m-d'))) {
            return self::OUTCOME_NOT_DUE;
        }

        $lead = $devis->getLead();
        $stop = match (true) {
            null === $lead => 'Prospect supprimé',
            'CLIENT' === $lead->getStatus() => 'Prospect devenu client',
            $lead->isDoNotContact() => 'Prospect « ne plus contacter »',
            $this->oppositions->anyOf([ProspectionSender::emailHash($lead->getEmail()), ProspectionSender::phoneHash($lead->getPhone())]) => 'Prospect désinscrit (liste d\'opposition)',
            default => null,
        };
        if (null !== $stop) {
            $devis->stopReminders($stop, $now);
            $this->em->flush();

            return self::OUTCOME_STOPPED;
        }

        if (Lead::TYPE_PROFESSIONAL !== $lead->getProspectType() || !$lead->getEmail()) {
            // Pas d'envoi automatique : l'utilisateur décide.
            if (!in_array($lead->getStatus(), ['CLIENT', 'LOST'], true)) {
                $lead->setStatus('TO_FOLLOW_UP');
            }
            $devis->stopReminders(!$lead->getEmail() ? 'Aucune adresse e-mail : à relancer à la main' : 'Particulier ou type inconnu : à relancer à la main', $now);
            $this->em->flush();

            return self::OUTCOME_MANUAL;
        }

        $isLast = 1 === $devis->getReminderCount();
        $send = $this->sender->sendEmail($lead, $this->subject($devis, $isLast), $this->body($devis, $isLast, $settings), self::ORIGIN);
        if (in_array($send->getStatus(), [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED], true)) {
            $devis->markReminderSent($now);
            $this->em->flush();

            return self::OUTCOME_SENT;
        }

        // Plafond atteint ou échec du fournisseur : réessayé au prochain passage.
        return self::OUTCOME_POSTPONED;
    }

    private function subject(Devis $devis, bool $isLast): string
    {
        return sprintf('%sVotre devis DP Services N°%d', $isLast ? 'Dernière relance — ' : 'Relance — ', (int) $devis->getId());
    }

    private function body(Devis $devis, bool $isLast, CompanySettings $settings): string
    {
        return sprintf(
            "Bonjour,\n\nNous vous avons adressé le devis N°%d le %s. Avez-vous pu le consulter ?\n%s\n\nCordialement,\n%s",
            (int) $devis->getId(),
            $devis->getSentAt()?->format('d/m/Y'),
            $isLast
                ? 'Sans retour de votre part, nous ne vous relancerons plus à son sujet. Nous restons à votre disposition pour l\'adapter.'
                : 'Nous restons à votre disposition pour toute question ou pour l\'adapter à vos besoins.',
            $settings->getEmailSignature(),
        );
    }
}
