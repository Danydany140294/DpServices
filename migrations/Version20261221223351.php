<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261221223351 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Décision 7 : jeton d'activation de compte (empreinte SHA-256 et date d'expiration).";
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE "user" ADD activation_token_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD activation_token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D6491AA6E37A ON "user" (activation_token_hash)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_8D93D6491AA6E37A');
        $this->addSql('ALTER TABLE "user" DROP activation_token_hash');
        $this->addSql('ALTER TABLE "user" DROP activation_token_expires_at');
    }
}
