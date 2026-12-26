<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partie 5 (27/12/2026) : réglages de la vitrine (e-mail aux admins, effacement des demandes sans suite),
 * et statut à part « Hors zone » pour les demandes hors zone déjà reçues (seulement celles encore « Nouveau »).
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partie 5 : e-mail aux admins pour la vitrine (activé), effacement des demandes sans suite (désactivé), statut Hors zone';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings ADD vitrine_email_admins BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE company_settings ADD vitrine_purge_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql("UPDATE lead SET status = 'OUT_OF_AREA' WHERE source = 'vitrine-hors-zone' AND status = 'NEW'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE lead SET status = 'NEW' WHERE status = 'OUT_OF_AREA'");
        $this->addSql('ALTER TABLE company_settings DROP vitrine_purge_enabled');
        $this->addSql('ALTER TABLE company_settings DROP vitrine_email_admins');
    }
}
