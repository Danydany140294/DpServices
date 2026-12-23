<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Session 4, point B5 : prestation par défaut des missions Google choisie dans Paramètres (vide = ancienne règle). */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Session 4 B5 : prestation par défaut dans Paramètres';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings ADD default_service_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE company_settings ADD CONSTRAINT FK_FDD2B5A8A57FFD85 FOREIGN KEY (default_service_id) REFERENCES cleaning_service (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_FDD2B5A8A57FFD85 ON company_settings (default_service_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_settings DROP CONSTRAINT FK_FDD2B5A8A57FFD85');
        $this->addSql('DROP INDEX IDX_FDD2B5A8A57FFD85');
        $this->addSql('ALTER TABLE company_settings DROP default_service_id');
    }
}
