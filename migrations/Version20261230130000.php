<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * SUITE B12 : index pour 2 000 prospects et plus (ajouts seuls, aucune donnée touchée).
 */
final class Version20261230130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Acquisition : index (prospects, devis, échanges)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_lead_status_suivi ON lead (status, next_follow_up)');
        $this->addSql('CREATE INDEX idx_lead_source_cree ON lead (source, created_at)');
        $this->addSql('CREATE INDEX idx_lead_score ON lead (score)');
        $this->addSql('CREATE INDEX idx_devis_status_envoi ON devis (status, sent_at)');
        $this->addSql('CREATE INDEX idx_lead_activity_date ON lead_activity (activity_date)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_lead_status_suivi');
        $this->addSql('DROP INDEX idx_lead_source_cree');
        $this->addSql('DROP INDEX idx_lead_score');
        $this->addSql('DROP INDEX idx_devis_status_envoi');
        $this->addSql('DROP INDEX idx_lead_activity_date');
    }
}
