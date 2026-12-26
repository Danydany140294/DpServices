<?php

namespace App\Service\Report;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Entity\User;
use App\Service\Company\CompanySettingsProvider;
use App\Service\DevisPdfService;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Twig\Environment;

/**
 * Session 4, point A1 : rapport mensuel d'un propriétaire.
 *
 * Contenu volontairement limité : logements, ménages terminés (date, prestation,
 * prénom de l'agent, durée réelle si connue, sinon durée prévue), ménages annulés,
 * totaux. Jamais de montant (ce n'est pas une facture), de code d'accès, de
 * problème signalé ni de nom de famille d'agent.
 */
final class OwnerMonthlyReport
{
    public const MONTHS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanySettingsProvider $company,
        private readonly DevisPdfService $pdf,
        private readonly Environment $twig,
        private readonly LocalTime $localTime,
        private readonly ReportPhotos $photos,
    ) {
    }

    /** Premier jour du mois « AAAA-MM », ou null si le mois est invalide ou dans le futur. */
    public static function parsePeriod(string $period, ?\DateTimeImmutable $now = null): ?\DateTimeImmutable
    {
        if (1 !== preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period)) {
            return null;
        }
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $period.'-01');
        $current = ($now ?? new \DateTimeImmutable())->modify('first day of this month')->setTime(0, 0);

        return false === $first || $first > $current ? null : $first;
    }

    public static function previousPeriod(?\DateTimeImmutable $now = null): string
    {
        return ($now ?? new \DateTimeImmutable())->modify('first day of last month')->format('Y-m');
    }

    public static function label(string $period): string
    {
        [$y, $m] = array_map('intval', explode('-', $period));

        return (self::MONTHS[$m] ?? '?').' '.$y;
    }

    public static function minutes(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return 0 === $m ? $h.' h' : sprintf('%d h %02d', $h, $m);
    }

    /**
     * @return array{owner: User, period: string, label: string, properties: list<Property>, done: list<array<string, mixed>>, cancelled: list<array<string, mixed>>, totalDone: int, totalCancelled: int, totalMinutes: int, totalLabel: string, hasPlannedDurations: bool, empty: bool, avecPhotos: bool}
     */
    public function build(User $owner, string $period, bool $avecPhotos = false): array
    {
        $first = self::parsePeriod($period) ?? throw new \InvalidArgumentException('Mois invalide.');
        $next = $first->modify('first day of next month');

        $properties = $this->em->getRepository(Property::class)->findBy(['owner' => $owner], ['name' => 'ASC', 'id' => 'ASC']);
        $missions = $this->em->createQueryBuilder()
            ->select('r', 'p', 's', 'c')
            ->from(CleaningRequest::class, 'r')
            ->join('r.property', 'p')
            ->leftJoin('r.service', 's')
            ->leftJoin('r.assignedCleaner', 'c')
            ->where('p.owner = :owner')
            ->andWhere('r.scheduledDate >= :first AND r.scheduledDate < :next')
            ->andWhere('r.status IN (:statuses)')
            ->setParameter('owner', $owner)
            ->setParameter('first', $first)
            ->setParameter('next', $next)
            ->setParameter('statuses', [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED])
            ->orderBy('r.scheduledDate', 'ASC')->addOrderBy('r.scheduledTime', 'ASC')->addOrderBy('r.id', 'ASC')
            ->getQuery()->getResult();

        $done = [];
        $cancelled = [];
        $total = 0;
        $planned = false;
        foreach ($missions as $m) {
            /** @var CleaningRequest $m */
            $row = [
                'date' => $m->getScheduledDate()?->format('d/m/Y'),
                'time' => $m->getScheduledTime()?->format('H:i').LocalTime::zoneSuffix($this->localTime->zoneForMission($m)),
                'property' => $m->getProperty()?->getName(),
                'service' => $m->getService()?->getName(),
            ];
            if (CleaningRequest::STATUS_CANCELLED === $m->getStatus()) {
                $cancelled[] = $row;
                continue;
            }
            $start = $m->getStartedAt();
            $end = $m->getFinishedAt();
            if (null !== $start && null !== $end && $end > $start) {
                $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
                $real = true;
            } else {
                $minutes = (int) $m->getService()?->getDuration();
                $real = false;
                $planned = true;
            }
            $total += $minutes;
            $done[] = $row + [
                // Prénom seulement : jamais le nom de famille de l'agent.
                'agent' => $m->getAssignedCleaner()?->getFirstname(),
                // Heures réelles ramenées au fuseau du logement (début et fin sont enregistrés en heure du serveur).
                'hours' => $real ? sprintf('%s – %s', \DateTimeImmutable::createFromInterface($start)->setTimezone($this->localTime->zoneForMission($m))->format('H:i'), \DateTimeImmutable::createFromInterface($end)->setTimezone($this->localTime->zoneForMission($m))->format('H:i')) : null,
                'duration' => self::minutes($minutes),
                'real' => $real,
                // LOT 9.2 b : photos seulement dans le PDF (l'aperçu à l'écran a déjà le lien vers chaque ménage).
                'photos' => $avecPhotos ? $this->photos->pour($owner, $m) : null,
            ];
        }

        return [
            'owner' => $owner,
            'period' => $period,
            'label' => self::label($period),
            'properties' => $properties,
            'done' => $done,
            'cancelled' => $cancelled,
            'totalDone' => count($done),
            'totalCancelled' => count($cancelled),
            'totalMinutes' => $total,
            'totalLabel' => self::minutes($total),
            'hasPlannedDurations' => $planned,
            'empty' => [] === $done && [] === $cancelled,
            'avecPhotos' => $avecPhotos,
        ];
    }

    public function pdf(User $owner, string $period): string
    {
        $dompdf = new Dompdf($this->pdf->createOptions());
        $dompdf->loadHtml($this->twig->render('report/owner_monthly_pdf.html.twig', [
            'report' => $this->build($owner, $period, true),
            'company' => $this->company->get(),
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    public static function filename(string $period): string
    {
        return 'rapport-'.$period.'.pdf';
    }
}
