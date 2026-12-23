<?php

namespace App\Command;

use App\Repository\GoogleEventDuplicates;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Session 4, point A3 : liste les missions rattachées au même événement Google.
 * LECTURE SEULE : ne modifie ni ne supprime rien. Code de sortie 1 s'il y a des doublons.
 */
#[AsCommand(name: 'app:google:duplicates', description: 'Liste (sans rien modifier) les missions qui partagent le même événement Google.')]
final class GoogleDuplicatesCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rows = GoogleEventDuplicates::find($this->connection);
        if ([] === $rows) {
            $io->success('Aucun doublon : chaque événement Google est rattaché à une seule mission.');

            return Command::SUCCESS;
        }
        $io->warning(sprintf('%d événement(s) Google rattaché(s) à plusieurs missions. Rien n\'a été modifié.', count($rows)));
        $io->table(['Événement Google', 'Missions n°', 'Nombre'], array_map(fn ($r) => [$r['google_event_id'], $r['ids'], $r['n']], $rows));
        $io->text([
            'Pour chaque ligne : ouvrez les missions dans l\'application, gardez la bonne,',
            'annulez ou supprimez les autres, puis relancez cette commande jusqu\'à « Aucun doublon ».',
        ]);

        return Command::FAILURE;
    }
}
