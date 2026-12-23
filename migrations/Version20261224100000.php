<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Session 4, point A2 : relances automatiques des devis (désactivées par défaut). */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Session 4 A2 : relances automatiques des devis';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings ADD quote_reminder_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE company_settings ADD quote_reminder_first_days INT DEFAULT 7 NOT NULL');
        $this->addSql('ALTER TABLE company_settings ADD quote_reminder_second_days INT DEFAULT 14 NOT NULL');
        $this->addSql('ALTER TABLE devis ADD reminder_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE devis ADD first_reminder_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD second_reminder_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD reminder_stopped_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD reminder_stop_reason VARCHAR(160) DEFAULT NULL');
        // Devis déjà envoyés avant cette version : pas de relance automatique rétroactive.
        $this->addSql("UPDATE devis SET reminder_stopped_at = NOW(), reminder_stop_reason = 'Envoyé avant l''activation des relances automatiques' WHERE status = 'envoye'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE devis DROP reminder_count, DROP first_reminder_at, DROP second_reminder_at, DROP reminder_stopped_at, DROP reminder_stop_reason');
        $this->addSql('ALTER TABLE company_settings DROP quote_reminder_enabled, DROP quote_reminder_first_days, DROP quote_reminder_second_days');
    }
}
