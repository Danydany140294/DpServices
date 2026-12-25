<?php

namespace App\Service\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Service\ActivityLogService;
use App\Service\EmailService;
use App\Service\GoogleSyncService;
use App\Service\NotificationService;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * SEUL endroit où sont décrits les passages d'un statut de mission à l'autre :
 * qui peut agir, depuis quel statut, vers quel statut, qui est prévenu et
 * l'effet sur Google Agenda. Les contrôleurs n'appliquent aucune règle de
 * statut eux-mêmes : ils demandent can() / assertCan() puis appellent l'action.
 *
 * Règles de notification : celui qui agit n'est jamais prévenu de sa propre
 * action ; SMS seulement pour ce qui touche une mission validée et à venir
 * (ou déjà prévu par SMS auparavant), sinon notification dans l'application.
 */
final class MissionWorkflow
{
    public const VALIDATE = 'validate';
    public const RESCHEDULE = 'reschedule';
    public const OWNER_EDIT = 'owner_edit';
    public const OWNER_CANCEL = 'owner_cancel';
    public const AGENT_COMPLETE = 'agent_complete';
    public const VALIDATE_COMPLETION = 'validate_completion';
    public const REJECT_COMPLETION = 'reject_completion';
    public const ADMIN_COMPLETE = 'admin_complete';
    public const ADMIN_CANCEL = 'admin_cancel';
    public const AGENT_START = 'agent_start';
    public const CORRECT_TIMES = 'correct_times';

    private const P = CleaningRequest::STATUS_PENDING;
    private const V = CleaningRequest::STATUS_VALIDATED;
    private const A = CleaningRequest::STATUS_AWAITING_VALIDATION;
    private const C = CleaningRequest::STATUS_COMPLETED;
    private const X = CleaningRequest::STATUS_CANCELLED;
    private const M = CleaningRequest::STATUS_PENDING_MODIFICATION;

    /**
     * Tableau des transitions (reproduit dans var/audit/parcours-roles.md).
     * role : ROLE_ADMIN, ROLE_OWNER (propriétaire du logement), ROLE_CLEANER (agent assigné).
     * to : null = le statut ne change pas.
     */
    public const RULES = [
        self::VALIDATE => ['label' => 'Valider', 'role' => 'ROLE_ADMIN', 'from' => [self::P], 'to' => self::V,
            'notify' => 'agent assigné (SMS) et propriétaire', 'google' => 'événement mis à jour'],
        self::RESCHEDULE => ['label' => 'Modifier', 'role' => 'ROLE_ADMIN', 'from' => [self::P, self::V, self::M], 'to' => null,
            'notify' => 'ancien et nouvel agent, propriétaire (SMS aux agents si validée et à venir)', 'google' => 'événement déplacé'],
        self::OWNER_EDIT => ['label' => 'Modifier', 'role' => 'ROLE_OWNER', 'from' => [self::P], 'to' => null,
            'notify' => 'administrateurs, agent assigné', 'google' => 'événement mis à jour'],
        // Session 3, point 9 : jusqu'à 24 h avant l'heure prévue (OwnerCancellationPolicy).
        self::OWNER_CANCEL => ['label' => 'Annuler', 'role' => 'ROLE_OWNER', 'from' => [self::P, self::V, self::M], 'to' => self::X,
            'notify' => 'agent (SMS si validée et à venir) et administrateurs', 'google' => 'titre préfixé « ANNULÉ - »'],
        // Session 3, point 7 : le jour prévu ou après seulement.
        self::AGENT_COMPLETE => ['label' => 'Terminer', 'role' => 'ROLE_CLEANER', 'from' => [self::V], 'to' => self::A,
            'notify' => 'administrateurs', 'google' => 'aucun'],
        self::VALIDATE_COMPLETION => ['label' => 'Valider la fin', 'role' => 'ROLE_ADMIN', 'from' => [self::A], 'to' => self::C,
            'notify' => 'propriétaire (SMS, comme avant)', 'google' => 'aucun'],
        self::REJECT_COMPLETION => ['label' => 'Renvoyer à l\'agent', 'role' => 'ROLE_ADMIN', 'from' => [self::A], 'to' => self::V,
            'notify' => 'agent', 'google' => 'aucun'],
        self::ADMIN_COMPLETE => ['label' => 'Marquer terminée', 'role' => 'ROLE_ADMIN', 'from' => [self::V], 'to' => self::C,
            'notify' => 'propriétaire (SMS, comme avant) ; agent dans l\'appli (session 3, point 14)', 'google' => 'aucun'],
        self::ADMIN_CANCEL => ['label' => 'Annuler', 'role' => 'ROLE_ADMIN', 'from' => [self::P, self::V, self::M], 'to' => self::X,
            'notify' => 'agent (SMS si validée et à venir) et propriétaire', 'google' => 'titre préfixé « ANNULÉ - »'],
        // Partie 2 e. « Commencer » : le jour de la mission ou après, une seule fois.
        self::AGENT_START => ['label' => 'Commencer', 'role' => 'ROLE_CLEANER', 'from' => [self::V], 'to' => null,
            'notify' => 'personne', 'google' => 'aucun'],
        self::CORRECT_TIMES => ['label' => 'Corriger les heures', 'role' => 'ROLE_ADMIN', 'from' => [self::V, self::A, self::C], 'to' => null,
            'notify' => 'personne (trace dans le journal)', 'google' => 'aucun'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotificationService $notifications,
        private readonly GoogleSyncService $google,
        private readonly ActivityLogService $journal,
        private readonly EmailService $emails,
        private readonly LoggerInterface $logger,
        private readonly LocalTime $time,
    ) {
    }

    // ---------------------------------------------------------------- règles

    public function can(string $action, CleaningRequest $m, ?UserInterface $actor): bool
    {
        $rule = self::RULES[$action] ?? null;
        if (null === $rule || !$actor instanceof User || !$actor->isActive()) {
            return false;
        }
        if (!in_array($m->getStatus(), $rule['from'], true)) {
            return false;
        }
        if (self::AGENT_START === $action && (null !== $m->getStartedAt() || $m->getScheduledDate()?->format('Y-m-d') > $this->today($m))) {
            return false;
        }
        // Session 3, point 9 (décision) : le propriétaire annule jusqu'à 24 h avant l'heure prévue.
        if (self::OWNER_CANCEL === $action && !OwnerCancellationPolicy::allows($this->time->scheduledAt($m), $this->now())) {
            return false;
        }
        // Session 3, point 7 (décision) : l'agent ne termine pas une mission avant le jour prévu.
        if (self::AGENT_COMPLETE === $action && (null === $m->getScheduledDate() || $m->getScheduledDate()->format('Y-m-d') > $this->today($m))) {
            return false;
        }

        return match ($rule['role']) {
            'ROLE_ADMIN' => in_array('ROLE_ADMIN', $actor->getRoles(), true),
            'ROLE_OWNER' => in_array('ROLE_OWNER', $actor->getRoles(), true) && $m->getProperty()?->getOwner()?->getId() === $actor->getId(),
            'ROLE_CLEANER' => in_array('ROLE_CLEANER', $actor->getRoles(), true) && $m->getAssignedCleaner()?->getId() === $actor->getId(),
        };
    }

    /** Session 3, point 9 : le propriétaire pourrait annuler, mais il est à moins de 24 h de l'heure prévue. */
    public function ownerCancelTooLate(CleaningRequest $m, ?UserInterface $actor): bool
    {
        return $actor instanceof User && $actor->isActive()
            && in_array('ROLE_OWNER', $actor->getRoles(), true)
            && $m->getProperty()?->getOwner()?->getId() === $actor->getId()
            && in_array($m->getStatus(), self::RULES[self::OWNER_CANCEL]['from'], true)
            && !OwnerCancellationPolicy::allows($this->time->scheduledAt($m), $this->now());
    }

    public function assertCan(string $action, CleaningRequest $m, ?UserInterface $actor): void
    {
        if (!$this->can($action, $m, $actor)) {
            throw new AccessDeniedException(sprintf('Action « %s » impossible sur une mission « %s ».', self::RULES[$action]['label'] ?? $action, $m->getStatusLabel()));
        }
    }

    /** @return list<string> actions possibles pour cet utilisateur, dans l'ordre du tableau */
    public function allowedActions(CleaningRequest $m, ?UserInterface $actor): array
    {
        return array_values(array_filter(array_keys(self::RULES), fn (string $a) => $this->can($a, $m, $actor)));
    }

    public static function label(string $action): string
    {
        return self::RULES[$action]['label'] ?? $action;
    }

    // -------------------------------------------------------------- actions

    /**
     * Instantané à prendre AVANT de lier un formulaire (qui modifie l'entité).
     *
     * @return array{date: ?string, time: ?string, cleaner: ?User, status: ?string}
     */
    public function snapshot(CleaningRequest $m): array
    {
        return [
            'date' => $m->getScheduledDate()?->format('Y-m-d'),
            'time' => $m->getScheduledTime()?->format('H:i'),
            'cleaner' => $m->getAssignedCleaner(),
            'status' => $m->getStatus(),
        ];
    }

    /** Création d'une demande par le propriétaire : prévient les administrateurs. */
    public function ownerCreated(CleaningRequest $m, User $owner): void
    {
        $this->google->syncMissionToGoogle($m);
        $this->notifications->notifyAdmins(Notification::TYPE_REQUEST_CREATED, sprintf('Nouvelle demande de %s : %s.', $this->name($owner), $this->when($m)), '/admin/requests', $owner);
        $this->journal->log('Demande créée (propriétaire)', $this->when($m), $this->subject($m));
    }

    /** Création par l'administrateur (statut « en attente »). */
    public function adminCreated(CleaningRequest $m, User $admin): void
    {
        if ($m->getAssignedCleaner()) {
            $m->setAssignedAt(new \DateTime());
        }
        $this->em->flush();
        $this->google->syncMissionToGoogle($m);
        if (($agent = $m->getAssignedCleaner()) && $this->shouldNotify($agent, $admin)) {
            $this->notifications->notify($agent, Notification::TYPE_MISSION_ASSIGNED, 'Mission proposée (pas encore validée) : '.$this->when($m), '/cleaner');
        }
        $this->journal->log('Demande créée', $this->when($m), $this->subject($m));
    }

    /** @param array{date: ?string, time: ?string, cleaner: ?User, status: ?string} $before */
    public function validate(CleaningRequest $m, User $admin, array $before): void
    {
        $m->setStatus(self::V);
        if ($m->getAssignedCleaner() && ($before['cleaner']?->getId() !== $m->getAssignedCleaner()->getId() || null === $m->getAssignedAt())) {
            $m->setAssignedAt(new \DateTime());
            $m->setOpenedAt(null);
        }
        $this->touch($m);
        $this->em->flush();
        $this->google->syncMissionToGoogle($m);

        if (($agent = $m->getAssignedCleaner()) && $this->shouldNotify($agent, $admin)) {
            $this->notifications->notifyWithSms($agent, Notification::TYPE_MISSION_ASSIGNED, 'Nouvelle mission : '.$this->when($m), '/cleaner', $this->isUpcoming($m));
            try {
                $this->emails->sendMissionAssigned((string) $agent->getEmail(), (string) $agent->getFirstname(), (string) $m->getProperty()?->getName(), $m->getScheduledDate()->format('d/m/Y'), $m->getScheduledTime()->format('H:i'));
            } catch (\Throwable $e) {
                $this->logger->warning('Validation : e-mail à l\'agent non envoyé', ['mission' => $m->getId(), 'exception' => $e->getMessage()]);
            }
        }
        if ($before['cleaner'] && $before['cleaner']->getId() !== $m->getAssignedCleaner()?->getId() && $this->shouldNotify($before['cleaner'], $admin)) {
            $this->notifications->notify($before['cleaner'], Notification::TYPE_MISSION_CHANGED, 'Mission retirée de votre planning : '.$this->when($m), '/cleaner');
        }
        $this->notifyOwner($m, $admin, Notification::TYPE_MISSION_VALIDATED, 'Votre demande est validée : '.$this->when($m).($m->getAssignedCleaner() ? '' : ' (agent bientôt assigné)'));
        $this->journal->log('Demande validée', $this->when($m), $this->subject($m), ActivityLogService::diff(
            ['statut' => CleaningRequest::statusLabel($before['status']), 'agent' => $before['cleaner'] ? $this->name($before['cleaner']) : null],
            ['statut' => CleaningRequest::statusLabel(self::V), 'agent' => $m->getAssignedCleaner() ? $this->name($m->getAssignedCleaner()) : null],
            ['statut' => 'Statut', 'agent' => 'Agent'],
        ));
    }

    /**
     * Changement de date, d'heure ou d'agent (formulaire admin, calendrier, ou
     * propriétaire sur une demande en attente).
     *
     * @param array{date: ?string, time: ?string, cleaner: ?User, status: ?string} $before
     */
    public function rescheduled(CleaningRequest $m, User $actor, array $before): void
    {
        $oldWhen = $this->format($before['date'], $before['time']);
        $newWhen = $this->format($m->getScheduledDate()?->format('Y-m-d'), $m->getScheduledTime()?->format('H:i'));
        $scheduleChanged = $oldWhen !== $newWhen;
        $oldCleaner = $before['cleaner'];
        $newCleaner = $m->getAssignedCleaner();
        $cleanerChanged = $oldCleaner?->getId() !== $newCleaner?->getId();

        if ($cleanerChanged && $newCleaner) {
            $m->setAssignedAt(new \DateTime());
            $m->setOpenedAt(null);
        }
        if ($scheduleChanged) {
            $m->setOpenedAt(null);
        }
        $this->touch($m);
        $this->em->flush();
        $this->google->syncMissionToGoogle($m);

        if (!$scheduleChanged && !$cleanerChanged) {
            return;
        }
        $sms = self::V === $m->getStatus() && ($this->isUpcoming($m) || ($before['date'] && $this->isUpcomingAt($before['date'], $before['time'], $m)));
        $place = (string) $m->getProperty()?->getName();
        $scheduleText = $scheduleChanged ? sprintf(' : %s → %s', $oldWhen, $newWhen) : ' le '.$newWhen;

        if ($cleanerChanged) {
            if ($oldCleaner && $this->shouldNotify($oldCleaner, $actor)) {
                $this->notifications->notifyWithSms($oldCleaner, Notification::TYPE_MISSION_CHANGED, sprintf('Mission retirée de votre planning : %s, prévue le %s.', $place, $oldWhen), '/cleaner', $sms);
            }
            if ($newCleaner && $this->shouldNotify($newCleaner, $actor)) {
                $this->notifications->notifyWithSms($newCleaner, Notification::TYPE_MISSION_ASSIGNED, sprintf('Nouvelle mission : %s le %s.', $place, $newWhen), '/cleaner', $sms);
            }
        } elseif ($newCleaner && $this->shouldNotify($newCleaner, $actor)) {
            $this->notifications->notifyWithSms($newCleaner, Notification::TYPE_MISSION_CHANGED, sprintf('Mission déplacée, %s%s.', $place, $scheduleText), '/cleaner', $sms);
        }

        $changes = [];
        if ($scheduleChanged) {
            $changes[] = sprintf('date %s → %s', $oldWhen, $newWhen);
        }
        if ($cleanerChanged) {
            $changes[] = sprintf('agent %s → %s', $oldCleaner ? $this->name($oldCleaner) : 'aucun', $newCleaner ? $this->name($newCleaner) : 'aucun');
        }
        $summary = sprintf('Ménage %s modifié : %s.', $place, implode(', ', $changes));
        $this->notifyOwner($m, $actor, Notification::TYPE_MISSION_CHANGED, $summary);
        if (!in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
            $this->notifications->notifyAdmins(Notification::TYPE_REQUEST_UPDATED, sprintf('%s a modifié sa demande. %s', $this->name($actor), $summary), '/admin/requests', $actor);
        }
        $changeList = [];
        if ($scheduleChanged) {
            $changeList[] = ['field' => 'Date et heure', 'old' => $oldWhen, 'new' => $newWhen];
        }
        if ($cleanerChanged) {
            $changeList[] = ['field' => 'Agent', 'old' => $oldCleaner ? $this->name($oldCleaner) : null, 'new' => $newCleaner ? $this->name($newCleaner) : null];
        }
        $this->journal->log('Mission modifiée', $summary, $this->subject($m), $changeList);
    }

    public function cancel(CleaningRequest $m, User $actor): void
    {
        $byOwner = $this->can(self::OWNER_CANCEL, $m, $actor) && !in_array('ROLE_ADMIN', $actor->getRoles(), true);
        $this->assertCan($byOwner ? self::OWNER_CANCEL : self::ADMIN_CANCEL, $m, $actor);
        $wasValidated = self::V === $m->getStatus();

        $m->setStatus(self::X);
        $this->touch($m);
        $this->em->flush();
        $this->google->syncMissionToGoogle($m);

        if (($agent = $m->getAssignedCleaner()) && $this->shouldNotify($agent, $actor)) {
            $this->notifications->notifyWithSms($agent, Notification::TYPE_MISSION_CANCELLED, 'Mission annulée : '.$this->when($m), '/cleaner', $wasValidated && $this->isUpcoming($m));
        }
        if ($byOwner) {
            $this->notifications->notifyAdmins(Notification::TYPE_REQUEST_CANCELLED, sprintf('Demande annulée par %s : %s.', $this->name($actor), $this->when($m)), '/admin/requests', $actor);
        } else {
            $this->notifyOwner($m, $actor, Notification::TYPE_MISSION_CANCELLED, 'Votre ménage est annulé : '.$this->when($m));
        }
        $this->journal->log($byOwner ? 'Demande annulée (propriétaire)' : 'Demande annulée', $this->when($m), $this->subject($m), [['field' => 'Statut', 'old' => CleaningRequest::statusLabel($wasValidated ? self::V : self::P), 'new' => CleaningRequest::statusLabel(self::X)]]);
    }

    public function agentComplete(CleaningRequest $m, User $agent): void
    {
        $this->assertCan(self::AGENT_COMPLETE, $m, $agent);
        $m->setStatus(self::A);
        // Heure du serveur, jamais celle envoyée par le téléphone.
        $m->setFinishedAt($this->now());
        $this->em->flush();
        $this->notifications->notifyAdmins(
            Notification::TYPE_MISSION_AWAITING_VALIDATION,
            sprintf('%s a terminé la mission %s : à valider.', $this->name($agent), $this->when($m)),
            '/admin/requests?status='.self::A,
            $agent,
        );
        $this->journal->log('Mission terminée par l\'agent (à valider)', $this->when($m), $this->subject($m));
    }

    /** Valider la fin (depuis « fin à valider ») ou marquer terminée (depuis « validée »). */
    public function complete(CleaningRequest $m, User $admin): void
    {
        $byAdminAlone = self::V === $m->getStatus();
        $this->assertCan($byAdminAlone ? self::ADMIN_COMPLETE : self::VALIDATE_COMPLETION, $m, $admin);
        $m->setStatus(self::C);
        $this->em->flush();
        // Session 3, point 14 : l'agent n'a pas déclaré la fin lui-même : il est prévenu dans l'appli.
        if ($byAdminAlone && ($agent = $m->getAssignedCleaner()) && $this->shouldNotify($agent, $admin)) {
            $this->notifications->notify($agent, Notification::TYPE_MISSION_COMPLETED, sprintf('Mission %s marquée terminée par l\'administrateur.', $this->when($m)), '/cleaner/history');
        }
        $owner = $m->getProperty()?->getOwner();
        if ($owner && $this->shouldNotify($owner, $admin)) {
            $this->notifications->notifyMissionCompleted($owner, $m);
        }
        $this->journal->log('Mission terminée (validée)', $this->when($m), $this->subject($m));
    }

    public function rejectCompletion(CleaningRequest $m, User $admin, string $reason): void
    {
        $this->assertCan(self::REJECT_COMPLETION, $m, $admin);
        $m->setStatus(self::V);
        // La fin déclarée est refusée : l'agent la déclarera de nouveau. Le début reste.
        $m->setFinishedAt(null);
        $this->em->flush();
        if (($agent = $m->getAssignedCleaner()) && $this->shouldNotify($agent, $admin)) {
            $this->notifications->notify($agent, Notification::TYPE_MISSION_REJECTED, sprintf('Mission %s à reprendre%s', $this->when($m), '' !== $reason ? ' : '.$reason : '.'), '/cleaner');
        }
        $this->journal->log('Fin de mission refusée', $this->when($m).('' !== $reason ? ' — '.$reason : ''), $this->subject($m));
    }

    /** Partie 2 e : l'agent commence la mission (heure du serveur). */
    public function agentStart(CleaningRequest $m, User $agent): void
    {
        $this->assertCan(self::AGENT_START, $m, $agent);
        $m->setStartedAt($this->now());
        if (null === $m->getOpenedAt()) {
            $m->setOpenedAt(new \DateTime());
        }
        $this->em->flush();
        $this->journal->log('Mission commencée par l\'agent', $this->when($m).' — début '.$m->getStartedAt()?->format('H:i'), $this->subject($m));
    }

    /**
     * Partie 2 e : correction des heures réelles par l'admin, avec motif obligatoire.
     * Ancienne et nouvelle valeur sont gardées dans le journal d'activité.
     *
     * @throws \InvalidArgumentException message lisible si les heures sont incohérentes
     */
    public function correctTimes(CleaningRequest $m, User $admin, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, string $reason): void
    {
        $this->assertCan(self::CORRECT_TIMES, $m, $admin);
        $reason = trim($reason);
        if ('' === $reason) {
            throw new \InvalidArgumentException('Indiquez le motif de la correction.');
        }
        if (null !== $start && null !== $end && $end <= $start) {
            throw new \InvalidArgumentException('La fin doit être après le début.');
        }
        if (null !== $end && $end > $this->now()->modify('+5 minutes')) {
            throw new \InvalidArgumentException('La fin ne peut pas être dans le futur.');
        }
        if (null !== $start && $start > $this->now()->modify('+5 minutes')) {
            throw new \InvalidArgumentException('Le début ne peut pas être dans le futur.');
        }
        if (self::A === $m->getStatus() || self::C === $m->getStatus()) {
            if (null === $end) {
                throw new \InvalidArgumentException('Une mission terminée doit garder une heure de fin.');
            }
        }

        $fmt = static fn (?\DateTimeImmutable $d): string => $d?->format('d/m/Y H:i') ?? 'aucune';
        $old = sprintf('début %s, fin %s', $fmt($m->getStartedAt()), $fmt($m->getFinishedAt()));
        $new = sprintf('début %s, fin %s', $fmt($start), $fmt($end));
        if ($old === $new) {
            return;
        }
        $m->setStartedAt($start);
        $m->setFinishedAt($end);
        $this->em->flush();
        $this->journal->log('Heures réelles corrigées', sprintf('%s — avant : %s ; après : %s ; motif : %s', $this->when($m), $old, $new, mb_substr($reason, 0, 200)), $this->subject($m), [['field' => 'Heures réelles', 'old' => $old, 'new' => $new]]);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->time->now();
    }

    /** Date du jour à l'heure locale du logement de la mission (lot 2 : fuseau de son secteur). */
    private function today(CleaningRequest $m): string
    {
        return $this->time->todayString($this->time->zoneForMission($m));
    }

    // ------------------------------------------------------------- outils

    public function isUpcoming(CleaningRequest $m): bool
    {
        $at = $this->time->scheduledAt($m);

        return null !== $at && $at >= $this->now();
    }

    private function isUpcomingAt(string $date, ?string $time, CleaningRequest $m): bool
    {
        return new \DateTimeImmutable($date.' '.($time ?? '00:00'), $this->time->zoneForMission($m)) >= $this->now();
    }

    private function notifyOwner(CleaningRequest $m, User $actor, string $type, string $message): void
    {
        $owner = $m->getProperty()?->getOwner();
        if ($owner && $this->shouldNotify($owner, $actor)) {
            $this->notifications->notify($owner, $type, $message, '/owner/requests');
        }
    }

    /** On ne prévient jamais celui qui agit, ni un compte désactivé (pas de SMS à un ancien agent). */
    private function shouldNotify(User $recipient, User $actor): bool
    {
        return $recipient->isActive() && $recipient->getId() !== $actor->getId();
    }

    /** Changement local à pousser vers Google (règle « le plus récent gagne »). */
    private function touch(CleaningRequest $m): void
    {
        $m->setLocalChangedAt(new \DateTimeImmutable());
    }

    private function when(CleaningRequest $m): string
    {
        return sprintf('%s le %s', $m->getProperty()?->getName(), $this->format($m->getScheduledDate()?->format('Y-m-d'), $m->getScheduledTime()?->format('H:i')));
    }

    private function format(?string $date, ?string $time): string
    {
        if (null === $date) {
            return '—';
        }

        return \DateTimeImmutable::createFromFormat('Y-m-d', $date)->format('d/m/Y').($time ? ' à '.$time : '');
    }

    private function name(User $u): string
    {
        return trim($u->getFirstname().' '.$u->getLastname());
    }

    /** Partie 2 g : objet concerné dans l'historique. */
    private function subject(CleaningRequest $m): string
    {
        return sprintf('Mission n° %d (%s)', (int) $m->getId(), (string) $m->getProperty()?->getName());
    }
}
