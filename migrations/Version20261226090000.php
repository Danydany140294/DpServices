<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * LOT 3, correction : date de validation de la fin (pour effacer les photos de fin 90 jours après)
 * et réglage « effacement automatique » dans Paramètres, désactivé par défaut.
 * Ajouts seulement : aucune donnée existante n'est modifiée.
 */
final class Version20261226090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'LOT 3 : cleaning_request.completed_at et company_settings.mission_photo_purge_enabled';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cleaning_request ADD completed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE company_settings ADD mission_photo_purge_enabled BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cleaning_request DROP completed_at');
        $this->addSql('ALTER TABLE company_settings DROP mission_photo_purge_enabled');
    }
}
