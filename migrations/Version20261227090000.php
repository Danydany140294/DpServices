<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A3 (27/12/2026) : « Votre logement est prêt ». Deux colonnes AJOUTÉES à cleaning_request :
 *  - owner_ready_shown_at : ouverture plein écran déjà montrée au propriétaire (une seule fois par ménage) ;
 *  - owner_photos_seen_at : photos ouvertes par le propriétaire (la carte dorée de l'accueil disparaît).
 * Les ménages déjà terminés avant cette mise à jour sont marqués « déjà vus » (seulement ces deux nouvelles
 * colonnes sont remplies) : rien ne s'affiche pour eux. Aucune autre donnée n'est modifiée.
 */
final class Version20261227090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A3 : cleaning_request.owner_ready_shown_at et owner_photos_seen_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cleaning_request ADD owner_ready_shown_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE cleaning_request ADD owner_photos_seen_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql("UPDATE cleaning_request SET owner_ready_shown_at = NOW(), owner_photos_seen_at = NOW() WHERE status = 'COMPLETED'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cleaning_request DROP owner_ready_shown_at');
        $this->addSql('ALTER TABLE cleaning_request DROP owner_photos_seen_at');
    }
}
