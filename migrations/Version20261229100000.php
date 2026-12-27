<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partie 2 a (28/12/2026) : contenu complet des devis (ajouts seuls). Les devis existants ne changent pas :
 * pas de numéro rétroactif (ils gardent « N° 12 »), montants et lignes intacts.
 */
final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Devis : numéro DEV-AAAA-NNN, validité, conditions, logement, date prévue ; conditions dans Paramètres';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings ADD quote_conditions TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD numero VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD valable_jusqu_au DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD conditions TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD logement_adresse VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD logement_surface INT DEFAULT NULL');
        $this->addSql('ALTER TABLE devis ADD date_prevue DATE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_devis_numero ON devis (numero)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_devis_numero');
        foreach (['date_prevue', 'logement_surface', 'logement_adresse', 'conditions', 'valable_jusqu_au', 'numero'] as $col) {
            $this->addSql('ALTER TABLE devis DROP '.$col);
        }
        $this->addSql('ALTER TABLE company_settings DROP quote_conditions');
    }
}
