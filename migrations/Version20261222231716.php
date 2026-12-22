<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222231716 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partie 2 a : paramètres de l’entreprise (devis, e-mails), sans aucun secret';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE company_settings (id INT NOT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(30) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, address VARCHAR(255) DEFAULT NULL, siret VARCHAR(20) DEFAULT NULL, tagline VARCHAR(150) DEFAULT NULL, vat_mention VARCHAR(150) DEFAULT NULL, quote_validity_days INT NOT NULL, email_signature VARCHAR(120) NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE company_settings');
    }
}
