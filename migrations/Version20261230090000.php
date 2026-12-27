<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * SUITE B2 : prochaine action d'un prospect (libellé) et raison quand il est perdu. Ajouts seuls, vides par défaut.
 */
final class Version20261230090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Prospect : prochaine action et raison de la perte';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lead ADD next_action VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE lead ADD lost_reason VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lead DROP next_action');
        $this->addSql('ALTER TABLE lead DROP lost_reason');
    }
}
