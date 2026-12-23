<?php

namespace App\Command;

use App\Entity\Incident;
use App\Service\Incident\IncidentPhotoStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Session 3, point 32 : supprime les photos de signalement qui ne sont plus liées à aucun problème.
 *
 * Garde-fous :
 *  - sans --force, rien n'est supprimé : la commande liste seulement ce qu'elle ferait ;
 *  - seuls les fichiers au format des noms créés par IncidentPhotoStorage (32 caractères hexadécimaux
 *    + jpg/png/webp) sont concernés, directement dans le dossier (pas de sous-dossier, pas de lien) ;
 *  - un fichier plus récent que --min-age-hours (24 h par défaut) est gardé : il peut appartenir
 *    à un signalement en cours d'enregistrement.
 */
#[AsCommand(
    name: 'app:incident-photos:purge-orphans',
    description: 'Supprime les photos de signalement liées à aucun problème (simulation sans --force).',
)]
final class IncidentPhotoPurgeCommand extends Command
{
    public const NAME_PATTERN = '/^[0-9a-f]{32}\.(jpg|png|webp)$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IncidentPhotoStorage $photos,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Supprimer vraiment (sinon simple simulation)');
        $this->addOption('min-age-hours', null, InputOption::VALUE_REQUIRED, 'Âge minimum d\'un fichier pour être supprimé', 24);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = $this->photos->directory();
        if (!is_dir($dir)) {
            $io->success('Aucun dossier de photos : rien à faire.');

            return Command::SUCCESS;
        }
        $minAge = max(0, (int) $input->getOption('min-age-hours')) * 3600;
        $force = (bool) $input->getOption('force');

        $used = array_flip(array_filter(array_column(
            $this->em->createQueryBuilder()->select('i.photo')->from(Incident::class, 'i')->where('i.photo IS NOT NULL')->getQuery()->getScalarResult(),
            'photo'
        )));

        $orphans = [];
        foreach (new \DirectoryIterator($dir) as $file) {
            if ($file->isDot() || $file->isLink() || !$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if (1 !== preg_match(self::NAME_PATTERN, $name) || isset($used[$name])) {
                continue;
            }
            if (time() - $file->getMTime() < $minAge) {
                continue;
            }
            $orphans[] = $file->getPathname();
        }

        if (!$force) {
            $io->note(sprintf('Simulation : %d photo(s) orpheline(s) seraient supprimées. Relancez avec --force pour les supprimer.', count($orphans)));

            return Command::SUCCESS;
        }
        $deleted = 0;
        foreach ($orphans as $path) {
            if (@unlink($path)) {
                ++$deleted;
            }
        }
        $io->success(sprintf('%d photo(s) orpheline(s) supprimée(s).', $deleted));

        return Command::SUCCESS;
    }
}
