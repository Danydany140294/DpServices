<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partie 3 (27/12/2026) : grille tarifaire modifiable, durées des prestations, temps de trajet.
 * Ajouts seuls. Les lignes de devis existantes reçoivent le libellé et l'unité de leur tarif actuel :
 * ensuite, renommer un tarif ne change plus jamais un devis déjà fait.
 */
final class Version20261228090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partie 3 : code et état actif des tarifs, libellé et unité recopiés dans les lignes de devis, durée à fixer, durée d\'une mission, temps de trajet (ajouts seuls)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tarif_prestation ADD code VARCHAR(60) DEFAULT NULL');
        $this->addSql('ALTER TABLE tarif_prestation ADD actif BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_258A4F77153098 ON tarif_prestation (code)');
        $this->addSql('ALTER TABLE devis_ligne ADD libelle VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE devis_ligne ADD unite VARCHAR(30) DEFAULT NULL');
        $this->addSql('UPDATE devis_ligne dl SET libelle = t.nom, unite = t.unite FROM tarif_prestation t WHERE dl.tarif_prestation_id = t.id');
        $this->addSql('ALTER TABLE cleaning_service ADD duree_a_fixer BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE cleaning_request ADD duree_minutes INT DEFAULT NULL');
        $this->addSql('ALTER TABLE company_settings ADD temps_trajet_minutes INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings DROP temps_trajet_minutes');
        $this->addSql('ALTER TABLE cleaning_request DROP duree_minutes');
        $this->addSql('ALTER TABLE cleaning_service DROP duree_a_fixer');
        $this->addSql('ALTER TABLE devis_ligne DROP unite');
        $this->addSql('ALTER TABLE devis_ligne DROP libelle');
        $this->addSql('DROP INDEX UNIQ_258A4F77153098');
        $this->addSql('ALTER TABLE tarif_prestation DROP actif');
        $this->addSql('ALTER TABLE tarif_prestation DROP code');
    }
}
