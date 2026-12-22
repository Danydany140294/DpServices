<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222232612 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partie 2 c : codes d’accès chiffrés et consignes des logements';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE property ADD access_codes_encrypted TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE property ADD instructions TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE property DROP access_codes_encrypted');
        $this->addSql('ALTER TABLE property DROP instructions');
    }
}
