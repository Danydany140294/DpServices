<?php

namespace App\Command;

use App\Service\AppMode;
use App\Service\Demo\DemoDataSeeder;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Remise à zéro de l'installation de DÉMONSTRATION (décision 1), prévue
 * toutes les 6 heures par cron sur demo.dpservicessud.fr.
 *
 * Double garde-fou : refus si DEMO_MODE n'est pas activé, et refus si le nom
 * de la base ne contient pas « demo » (hors environnement de test). La base
 * réelle ne peut donc pas être effacée par erreur de configuration simple.
 */
#[AsCommand(name: 'app:demo:reset', description: 'Efface et recrée les données inventées de la démo (refuse hors DEMO_MODE)')]
final class DemoResetCommand extends Command
{
    public function __construct(
        private readonly AppMode $appMode,
        private readonly Connection $connection,
        private readonly DemoDataSeeder $seeder,
        #[Autowire('%env(DEMO_PASSWORD)%')]
        private readonly string $demoPassword,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        // Session 4, point B8 : domaine des identifiants de démo (vide = demo.test).
        #[Autowire('%env(default::DEMO_EMAIL_DOMAIN)%')]
        private readonly ?string $emailDomain = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->appMode->isDemo()) {
            $io->error('Refusé : DEMO_MODE n\'est pas activé. Cette commande efface toutes les données et ne fonctionne que sur l\'installation de démonstration.');

            return Command::FAILURE;
        }
        $database = (string) $this->connection->getDatabase();
        if ('test' !== $this->environment && !str_contains(strtolower($database), 'demo')) {
            $io->error(sprintf('Refusé : la base « %s » ne contient pas « demo » dans son nom.', $database));

            return Command::FAILURE;
        }
        if (mb_strlen($this->demoPassword) < 8) {
            $io->error('Refusé : DEMO_PASSWORD (mot de passe des comptes de démo) doit faire au moins 8 caractères.');

            return Command::FAILURE;
        }

        $domain = strtolower(trim((string) $this->emailDomain));
        $domain = '' === $domain ? DemoDataSeeder::DEFAULT_DOMAIN : $domain;
        if (!DemoDataSeeder::isValidDomain($domain)) {
            $io->error('Refusé : DEMO_EMAIL_DOMAIN doit être un nom de domaine (ex. demo.test).');

            return Command::FAILURE;
        }

        $tables = $this->connection->fetchFirstColumn(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'"
        );
        $this->connection->beginTransaction();
        try {
            if ([] !== $tables) {
                $quoted = array_map(fn (string $t) => $this->connection->quoteSingleIdentifier($t), $tables);
                $this->connection->executeStatement('TRUNCATE '.implode(', ', $quoted).' RESTART IDENTITY CASCADE');
            }
            $counts = $this->seeder->seed($this->demoPassword, $domain);
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            $io->error('Échec, rien n\'a été modifié : '.$e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Démo remise à zéro dans « %s » : %s.', $database, implode(', ', array_map(fn ($k, $v) => "$v $k", array_keys($counts), $counts))));

        return Command::SUCCESS;
    }
}
