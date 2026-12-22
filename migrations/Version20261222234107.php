<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222234107 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partie 2 g : objet et valeurs avant/après dans l’historique';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE activity_log ADD subject VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE activity_log ADD changes JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE activity_log DROP subject');
        $this->addSql('ALTER TABLE activity_log DROP changes');
    }
}
