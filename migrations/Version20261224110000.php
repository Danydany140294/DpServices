<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Repository\GoogleEventDuplicates;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Session 4, point A3 : index unique sur cleaning_request.google_event_id.
 *
 * Vérifie D'ABORD les doublons : s'il y en a, la migration s'arrête avec un
 * message clair et ne modifie RIEN (aucune suppression automatique).
 * Les valeurs vides ('') sont ramenées à NULL (même sens : pas d'événement),
 * NULL restant permis en nombre par l'index unique.
 */
final class Version20261224110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Session 4 A3 : un événement Google = une seule mission';
    }

    public function up(Schema $schema): void
    {
        $duplicates = GoogleEventDuplicates::find($this->connection);
        $lines = array_map(fn ($r) => sprintf('  - événement %s : missions n° %s', $r['google_event_id'], $r['ids']), array_slice($duplicates, 0, 20));
        $this->abortIf(
            [] !== $duplicates,
            "Migration arrêtée, RIEN n'a été modifié : ".count($duplicates)." événement(s) Google sont rattachés à plusieurs missions.\n"
            .implode("\n", $lines)
            ."\nListe complète : php bin/console app:google:duplicates\n"
            ."Corrigez ces missions dans l'application (gardez la bonne, annulez les autres), puis relancez les migrations.",
        );

        $this->addSql("UPDATE cleaning_request SET google_event_id = NULL WHERE google_event_id = ''");
        $this->addSql('CREATE UNIQUE INDEX uniq_cleaning_request_google_event ON cleaning_request (google_event_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_cleaning_request_google_event');
    }
}
