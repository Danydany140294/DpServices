<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partie 1 b (28/12/2026) : commentaire court de l'agent sur une tâche de la checklist (ajout seul).
 */
final class Version20261229090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Checklist : commentaire de l\'agent sur une tâche (300 caractères)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_checklist_item ADD comment VARCHAR(300) DEFAULT NULL');
        $this->addSql('ALTER TABLE mission_checklist_item ADD commented_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission_checklist_item DROP commented_at');
        $this->addSql('ALTER TABLE mission_checklist_item DROP comment');
    }
}
