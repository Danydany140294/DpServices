<?php

namespace App\Command;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Entity\MissionPhoto;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Mission\MissionPhotoStorage;
use App\Service\Monitoring\ScheduledTaskMonitor;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * LOT 3 : efface les photos de fin de ménage 90 jours après la validation de la fin
 * (fichier ET ligne en base).
 *
 * Garde-fous :
 *  - sans --force, rien n'est effacé : la commande montre seulement ce qu'elle ferait ;
 *  - avec --force, rien n'est effacé tant que la case n'est pas cochée dans Paramètres
 *    (désactivé par défaut) ;
 *  - seules les missions « terminées » (fin validée) sont concernées ;
 *  - les photos d'une mission avec un problème encore ouvert (nouveau ou en cours) sont gardées.
 * Date de validation : completedAt ; pour une mission terminée avant le LOT 3, l'heure réelle de
 * fin, sinon le jour prévu.
 */
#[AsCommand(
    name: 'app:mission-photos:purge',
    description: 'Efface les photos de fin 90 jours après la validation (simulation sans --force ; à activer dans Paramètres).',
)]
final class MissionPhotoPurgeCommand extends Command
{
    public const DAYS = 90;
    public const NAME = 'app:mission-photos:purge';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MissionPhotoStorage $storage,
        private readonly CompanySettingsProvider $company,
        private readonly ActivityLogService $journal,
        private readonly ScheduledTaskMonitor $monitor,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Effacer vraiment (sinon simple simulation)');
    }

    /** @return list<MissionPhoto> */
    public function candidates(): array
    {
        $limit = $this->clock->now()->modify(sprintf('-%d days', self::DAYS));
        $open = $this->em->createQueryBuilder()
            ->select('1')->from(Incident::class, 'i')
            ->where('i.mission = m')->andWhere('i.status <> :resolved');

        $qb = $this->em->createQueryBuilder();

        return $qb->select('p', 'm')->from(MissionPhoto::class, 'p')->join('p.mission', 'm')
            ->where('m.status = :completed')
            ->andWhere('COALESCE(m.completedAt, m.finishedAt, m.scheduledDate) < :limit')
            ->andWhere($qb->expr()->not($qb->expr()->exists($open->getDQL())))
            ->setParameter('completed', CleaningRequest::STATUS_COMPLETED)
            ->setParameter('resolved', Incident::STATUS_RESOLVED)
            ->setParameter('limit', $limit)
            ->orderBy('p.id', 'ASC')
            ->getQuery()->getResult();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = (bool) $input->getOption('force');
        $enabled = $this->company->get()->isMissionPhotoPurgeEnabled();
        if ($force && !$enabled) {
            $io->note('Effacement des photos de fin désactivé (Paramètres) : rien n\'est effacé. Lancez sans --force pour voir ce qui serait effacé.');
            $this->monitor->notConfigured(self::NAME, 'Désactivé dans Paramètres');

            return Command::SUCCESS;
        }

        $photos = $this->candidates();
        $missions = [];
        foreach ($photos as $p) {
            $missions[$p->getMission()->getId()] = true;
        }
        if (!$force) {
            $io->title('Simulation : rien n\'est effacé');
            foreach ($photos as $p) {
                $io->writeln(sprintf('  mission %d, photo %d (%s)', $p->getMission()->getId(), $p->getId(), $p->getCreatedAt()->format('d/m/Y')));
            }
            $io->success(sprintf('%d photo(s) de %d mission(s) seraient effacées (plus de %d jours après la validation, aucun problème ouvert).%s',
                \count($photos), \count($missions), self::DAYS, $enabled ? '' : ' L\'effacement automatique est désactivé dans Paramètres.'));

            return Command::SUCCESS;
        }

        $done = 0;
        foreach ($photos as $p) {
            $this->storage->delete($p->getFilename());
            $this->em->remove($p);
            if (0 === ++$done % 100) {
                $this->em->flush();
            }
        }
        $this->em->flush();
        if ($done > 0) {
            $this->journal->log('Photos de fin effacées', sprintf('%d photo(s) de %d mission(s), %d jours après la validation', $done, \count($missions), self::DAYS));
        }
        $message = sprintf('%d photo(s) de fin effacée(s) (%d mission(s)).', $done, \count($missions));
        $this->monitor->successMessage(self::NAME, $message);
        $io->success($message);

        return Command::SUCCESS;
    }
}
