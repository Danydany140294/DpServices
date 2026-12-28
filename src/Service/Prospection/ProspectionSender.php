<?php

namespace App\Service\Prospection;

use App\Entity\Lead;
use App\Entity\ProspectionSend;
use App\Repository\ProspectionSendRepository;
use App\Repository\ProspectOppositionRepository;
use App\Service\AppMode;
use App\Service\LeadEmailService;
use App\Service\LeadSmsService;
use App\Service\Sms\PhoneNumberNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Point de passage OBLIGATOIRE de tout envoi de prospection (décision 5),
 * manuel comme planifié :
 *  - destinataires professionnels uniquement (particulier ou type inconnu : bloqué) ;
 *  - liste d'opposition et « ne plus contacter » respectés ;
 *  - plafond quotidien par canal (PROSPECTION_MAX_EMAILS_PER_DAY / _SMS_) ;
 *  - mode simulation (PROSPECTION_SIMULATION, et toujours en démo) ;
 *  - information du destinataire et lien de désinscription signé ;
 *  - chaque tentative est tracée (ProspectionSend).
 */
class ProspectionSender
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProspectionSendRepository $sends,
        private readonly ProspectOppositionRepository $oppositions,
        private readonly LeadEmailService $emailService,
        private readonly LeadSmsService $smsService,
        private readonly UnsubscribeSigner $signer,
        private readonly UrlGeneratorInterface $urls,
        private readonly AppMode $appMode,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(int:PROSPECTION_MAX_EMAILS_PER_DAY)%')]
        private readonly int $maxEmailsPerDay,
        #[Autowire('%env(int:PROSPECTION_MAX_SMS_PER_DAY)%')]
        private readonly int $maxSmsPerDay,
        #[Autowire('%env(bool:PROSPECTION_SIMULATION)%')]
        private readonly bool $simulation,
        private readonly \App\Service\Sms\MarketingSmsHours $smsHours,
    ) {
    }

    public function isSimulation(): bool
    {
        // En démo, toujours simulé (décision 2). Hors démo, EXTERNAL_SIMULATION rend
        // déjà les transports (SMS, e-mail) inoffensifs.
        return $this->simulation || $this->appMode->isDemo();
    }

    public function remainingToday(string $channel): int
    {
        $max = ProspectionSend::CHANNEL_SMS === $channel ? $this->maxSmsPerDay : $this->maxEmailsPerDay;

        return max(0, $max - $this->sends->countToday($channel));
    }

    public function sendEmail(Lead $lead, string $subject, string $body, string $origin = 'manual'): ProspectionSend
    {
        // Contrôles AVANT d'enregistrer la tentative (elle compterait sinon dans le plafond).
        $blocked = $this->blockReason($lead, ProspectionSend::CHANNEL_EMAIL, $subject, $body, $origin) ?? $this->doublon($lead, ProspectionSend::CHANNEL_EMAIL, $subject);
        $send = $this->start($lead, ProspectionSend::CHANNEL_EMAIL, $origin)->setSubject($subject);
        if (null !== $blocked) {
            return $this->finish($send, ProspectionSend::STATUS_BLOCKED, $blocked);
        }

        $url = $this->unsubscribeUrl($send);
        $fullBody = rtrim($body)."\n\n--\n".sprintf(
            "Vous recevez ce message car %s est référencée publiquement comme professionnel%s. Expéditeur : DP Services.\nPour ne plus recevoir de messages de notre part : %s",
            $lead->getCompanyName(),
            $lead->getCity() ? ' à '.$lead->getCity() : '',
            $url,
        );
        if (self::estDemandeVitrine($lead)) {
            // SUITE B5 : réponse à une demande de la vitrine, pas de la prospection.
            $fullBody = rtrim($body)."\n\n--\n".sprintf("Vous recevez ce message en réponse à votre demande sur notre site. Expéditeur : DP Services.\nPour ne plus recevoir de messages de notre part : %s", $url);
        }

        if ($this->isSimulation()) {
            return $this->finish($send, ProspectionSend::STATUS_SIMULATED, 'Mode simulation : rien n\'est parti');
        }
        try {
            $this->emailService->sendProspectionEmail($lead, $subject, $fullBody, $url);
        } catch (\Throwable $e) {
            $this->logger->warning('Prospection : envoi e-mail en échec', ['lead' => $lead->getId(), 'exception' => $e->getMessage()]);

            return $this->finish($send, ProspectionSend::STATUS_ERROR, 'Échec de l\'envoi : '.$e->getMessage());
        }

        return $this->finish($send, ProspectionSend::STATUS_SENT);
    }

    public function sendSms(Lead $lead, string $message, string $origin = 'manual'): ProspectionSend
    {
        $blocked = $this->blockReason($lead, ProspectionSend::CHANNEL_SMS, null, $message, $origin) ?? $this->doublon($lead, ProspectionSend::CHANNEL_SMS, null);
        $send = $this->start($lead, ProspectionSend::CHANNEL_SMS, $origin);
        if (null !== $blocked) {
            return $this->finish($send, ProspectionSend::STATUS_BLOCKED, $blocked);
        }

        // Session 4, point A4 : mention STOP attendue par Brevo ([STOP_CODE] remplacé par le numéro court) + lien de désinscription conservé.
        $fullMessage = trim($message).' DP Services. STOP au [STOP_CODE] ou : '.$this->unsubscribeUrl($send);

        if ($this->isSimulation()) {
            return $this->finish($send, ProspectionSend::STATUS_SIMULATED, 'Mode simulation : rien n\'est parti');
        }
        try {
            $this->smsService->sendSms($lead, $fullMessage);
        } catch (\Throwable $e) {
            $this->logger->warning('Prospection : envoi SMS en échec', ['lead' => $lead->getId(), 'exception' => $e->getMessage()]);

            return $this->finish($send, ProspectionSend::STATUS_ERROR, 'Échec de l\'envoi : '.$e->getMessage());
        }

        return $this->finish($send, ProspectionSend::STATUS_SENT);
    }

    /**
     * Raison du blocage, ou null si l'envoi est autorisé.
     */
    public function blockReason(Lead $lead, string $channel, ?string $subject = null, ?string $body = null, string $origin = 'manual'): ?string
    {
        // Partie 5 : une demande hors zone n'entre jamais dans la prospection.
        if (Lead::STATUS_HORS_ZONE === $lead->getStatus()) {
            return 'Demande hors zone reçue par la vitrine : jamais prospectée';
        }
        // SUITE B5 : une demande reçue par la vitrine n'est jamais une cible de prospection. Seule la réponse un par un
        // (origine « manual ») est permise, même à un particulier ; jamais de campagne, d'envoi groupé ou automatique.
        $vitrine = self::estDemandeVitrine($lead);
        if ($vitrine && self::ORIGINE_REPONSE !== $origin) {
            return 'Demande reçue par la vitrine : jamais dans une campagne ni un envoi automatique (réponse un par un seulement)';
        }
        if (!$vitrine && Lead::TYPE_PROFESSIONAL !== $lead->getProspectType()) {
            return Lead::TYPE_INDIVIDUAL === $lead->getProspectType()
                ? 'Particulier : la prospection n\'est autorisée qu\'envers les professionnels'
                : 'Type de prospect inconnu : indiquez « professionnel » dans la fiche avant tout envoi';
        }
        if ($lead->isDoNotContact()) {
            return 'Prospect marqué « ne plus contacter »';
        }
        if ($this->oppositions->anyOf([self::emailHash($lead->getEmail()), self::phoneHash($lead->getPhone())])) {
            return 'Destinataire inscrit sur la liste d\'opposition';
        }
        if (ProspectionSend::CHANNEL_EMAIL === $channel && !$lead->getEmail()) {
            return 'Aucune adresse e-mail';
        }
        if (ProspectionSend::CHANNEL_SMS === $channel && !$lead->getPhone()) {
            return 'Aucun numéro de téléphone';
        }
        if (ProspectionSend::CHANNEL_SMS === $channel && null !== ($hours = $this->smsHours->blockReason())) {
            return $hours;
        }
        if (null !== $body && '' === trim($body)) {
            return 'Message vide';
        }
        if (ProspectionSend::CHANNEL_EMAIL === $channel && (null === $subject || '' === trim($subject))) {
            return 'Objet vide';
        }
        // SUITE B7 : une variable de modèle restée vide ({prenom}…) : rien ne part.
        if ([] !== ($restes = \App\Service\Acquisition\ModelesMessages::restes(($subject ?? '').' '.($body ?? '')))) {
            return 'Variable non remplie : '.implode(', ', $restes).' (complétez la fiche ou retirez-la du texte)';
        }
        if (0 === $this->remainingToday($channel)) {
            return sprintf('Plafond quotidien atteint (%d %s par jour)', ProspectionSend::CHANNEL_SMS === $channel ? $this->maxSmsPerDay : $this->maxEmailsPerDay, ProspectionSend::CHANNEL_SMS === $channel ? 'SMS' : 'e-mails');
        }

        return null;
    }

    /**
     * Q6 (contrôles de la proposition b) : les garde-fous d'un envoi un par un, cochés ou non, pour l'écran « Écrire un
     * message ». Lecture seule : c'est toujours blockReason() qui décide au moment de l'envoi.
     *
     * @return list<array{ok: bool, libelle: string}>
     */
    public function controles(Lead $lead, string $channel): array
    {
        $sms = ProspectionSend::CHANNEL_SMS === $channel;
        $vitrine = self::estDemandeVitrine($lead);
        $type = $lead->getProspectType();
        $c = [];
        if (Lead::STATUS_HORS_ZONE === $lead->getStatus()) {
            $c[] = ['ok' => false, 'libelle' => 'Demande hors zone : jamais prospectée'];
        }
        $c[] = $vitrine
            ? ['ok' => true, 'libelle' => 'Demande reçue par le site : réponse un par un']
            : ['ok' => Lead::TYPE_PROFESSIONAL === $type, 'libelle' => Lead::TYPE_PROFESSIONAL === $type ? 'Professionnel' : (Lead::TYPE_INDIVIDUAL === $type ? 'Particulier : prospection interdite' : 'Type inconnu : indiquez « professionnel » dans la fiche')];
        $c[] = ['ok' => !$lead->isDoNotContact(), 'libelle' => $lead->isDoNotContact() ? 'Marqué « ne plus contacter »' : 'Pas marqué « ne plus contacter »'];
        $oppose = $this->oppositions->anyOf([self::emailHash($lead->getEmail()), self::phoneHash($lead->getPhone())]);
        $c[] = ['ok' => !$oppose, 'libelle' => $oppose ? 'Inscrit sur la liste d’opposition' : 'Pas sur la liste d’opposition'];
        $coordonnee = $sms ? $lead->getPhone() : $lead->getEmail();
        $c[] = ['ok' => null !== $coordonnee && '' !== trim($coordonnee), 'libelle' => $sms ? ($lead->getPhone() ? 'Numéro de téléphone présent' : 'Aucun numéro de téléphone') : ($lead->getEmail() ? 'Adresse e-mail présente' : 'Aucune adresse e-mail')];
        if ($sms) {
            $heures = $this->smsHours->blockReason();
            $c[] = ['ok' => null === $heures, 'libelle' => $heures ?? 'Heures d’envoi autorisées'];
        }
        $max = $sms ? $this->maxSmsPerDay : $this->maxEmailsPerDay;
        $reste = $this->remainingToday($channel);
        $c[] = ['ok' => $reste > 0, 'libelle' => sprintf('Plafond du jour : %d %s sur %d', $max - $reste, $sms ? 'SMS' : 'e-mail'.($max - $reste > 1 ? 's' : ''), $max)];

        return $c;
    }

    /** SUITE B5 : la seule origine permise pour une demande de la vitrine, la réponse un par un. */
    public const ORIGINE_REPONSE = 'manual';

    public static function estDemandeVitrine(Lead $lead): bool
    {
        return str_starts_with((string) $lead->getSource(), 'vitrine');
    }

    public static function emailHash(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return '' === $email ? null : hash('sha256', 'email:'.$email);
    }

    public static function phoneHash(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ('' === $phone) {
            return null;
        }
        try {
            $phone = PhoneNumberNormalizer::normalize($phone);
        } catch (\Throwable) {
            $phone = (string) preg_replace('/\D+/', '', $phone);
        }

        return hash('sha256', 'phone:'.$phone);
    }

    /** SUITE B8 : délai pendant lequel le même envoi au même prospect est refusé (double clic, page renvoyée). */
    public const DELAI_DOUBLON = 120;

    /**
     * SUITE B8 : un double clic n'envoie jamais deux fois. Même prospect, même canal, même objet (e-mail),
     * déjà parti, simulé ou en cours depuis moins de 2 minutes : refusé.
     */
    private function doublon(Lead $lead, string $channel, ?string $subject): ?string
    {
        if (null === $lead->getId()) {
            return null;
        }
        $qb = $this->sends->createQueryBuilder('s')->select('COUNT(s.id)')
            ->andWhere('s.lead = :lead')->andWhere('s.channel = :c')->andWhere('s.status IN (:st)')->andWhere('s.createdAt >= :depuis')
            ->setParameter('lead', $lead)->setParameter('c', $channel)
            ->setParameter('st', [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED, ProspectionSend::STATUS_PENDING])
            ->setParameter('depuis', new \DateTimeImmutable('-'.self::DELAI_DOUBLON.' seconds'));
        if (ProspectionSend::CHANNEL_EMAIL === $channel) {
            $qb->andWhere('s.subject = :o')->setParameter('o', (string) $subject);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0
            ? 'Ce message vient déjà de partir vers ce prospect (moins de 2 minutes) : rien n\'est renvoyé'
            : null;
    }

    private function start(Lead $lead, string $channel, string $origin): ProspectionSend
    {
        $send = new ProspectionSend($lead, $channel, $origin);
        $send->setHashes(self::emailHash($lead->getEmail()), self::phoneHash($lead->getPhone()));
        $this->em->persist($send);
        $this->em->flush(); // l'identifiant sert au lien de désinscription

        return $send;
    }

    private function finish(ProspectionSend $send, string $status, ?string $reason = null): ProspectionSend
    {
        $send->setOutcome($status, $reason);
        $this->em->flush();

        return $send;
    }

    private function unsubscribeUrl(ProspectionSend $send): string
    {
        return $this->urls->generate('app_prospect_unsubscribe', [
            'id' => $send->getId(),
            'sig' => $this->signer->sign((int) $send->getId()),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
