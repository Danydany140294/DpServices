<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 11, partie 4 : section « Pourquoi nous » de la vitrine (ajout seul, vide par défaut : section cachée).
 */
final class Version20261229110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Vitrine : « Pourquoi nous » (jusqu\'à 3 points)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE vitrine ADD pourquoi JSON DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vitrine DROP pourquoi');
    }
}
