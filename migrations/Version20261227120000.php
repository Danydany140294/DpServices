<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * LOT 8 (27/12/2026) : vitrine publique. Une table AJOUTÉE, « vitrine » (une seule ligne, créée au premier
 * enregistrement dans Paramètres). « publiee » vaut false : tant que l'administrateur ne coche pas
 * « Publier la vitrine », les visiteurs voient la page de connexion comme avant. Aucune donnée existante modifiée.
 */
final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'LOT 8 : table vitrine (réglages de la vitrine publique)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE vitrine (
                id INT NOT NULL,
                publiee BOOLEAN DEFAULT false NOT NULL,
                titre VARCHAR(120) DEFAULT NULL,
                accroche VARCHAR(300) DEFAULT NULL,
                prestations JSON DEFAULT '[]' NOT NULL,
                zone_codes_postaux TEXT DEFAULT NULL,
                zone_texte VARCHAR(200) DEFAULT NULL,
                horaires VARCHAR(200) DEFAULT NULL,
                delai_reponse VARCHAR(120) DEFAULT NULL,
                editeur VARCHAR(200) DEFAULT NULL,
                forme_capital VARCHAR(200) DEFAULT NULL,
                rcs VARCHAR(200) DEFAULT NULL,
                directeur_publication VARCHAR(200) DEFAULT NULL,
                hebergeur_nom VARCHAR(200) DEFAULT NULL,
                hebergeur_adresse VARCHAR(300) DEFAULT NULL,
                hebergeur_telephone VARCHAR(40) DEFAULT NULL,
                paire_avant VARCHAR(40) DEFAULT NULL,
                paire_apres VARCHAR(40) DEFAULT NULL,
                paire_legende VARCHAR(200) DEFAULT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE vitrine');
    }
}
