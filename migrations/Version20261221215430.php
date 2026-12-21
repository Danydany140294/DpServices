<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221215430 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Champ user.active (décision 10) et reprise des comptes marqués ROLE_DISABLED';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD active BOOLEAN DEFAULT true NOT NULL');
        // Les comptes « désactivés » par l'ancien bouton (rôle ROLE_DISABLED,
        // sans effet réel) deviennent vraiment inactifs, et le rôle est retiré.
        $this->addSql(<<<'SQL'
            UPDATE "user"
               SET active = false,
                   roles = (roles::jsonb - 'ROLE_DISABLED')::json
             WHERE roles::jsonb @> '["ROLE_DISABLED"]'::jsonb
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE "user"
               SET roles = (roles::jsonb || '["ROLE_DISABLED"]'::jsonb)::json
             WHERE active = false
            SQL);
        $this->addSql('ALTER TABLE "user" DROP active');
    }
}
