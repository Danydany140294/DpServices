<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * SUITE B3 : réglages du score dans Paramètres (ajout seul). Les 5 villes qui étaient écrites dans le code
 * sont recopiées, pour que les scores ne changent pas d'eux-mêmes.
 */
final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Paramètres : réglages du score des prospects';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings ADD score_reglages JSON DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE company_settings SET score_reglages = '{"villes": ["Montpellier", "Nîmes", "Sète", "Béziers", "Perpignan"]}'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings DROP score_reglages');
    }
}
