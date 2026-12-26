<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** LOT 9.4 b : carte « Bien démarrer » masquable (ajout seul, valeur par défaut : affichée). */
final class Version20261227150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'LOT 9.4 : colonne guide_masque sur user (ajout seul)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD guide_masque BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP guide_masque');
    }
}
