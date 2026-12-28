<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * SUITE B11 : durée de conservation des prospects (ajout seul, vide = désactivée).
 */
final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Paramètres : durée de conservation des prospects (désactivée par défaut)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings ADD prospect_conservation_mois INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings DROP prospect_conservation_mois');
    }
}
