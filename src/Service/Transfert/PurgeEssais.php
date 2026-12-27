<?php

namespace App\Service\Transfert;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Partie 4 B : efface les essais faits sur le vrai site avant son ouverture.
 *
 * Efface : missions (checklists, photos de fin, problèmes), prospects (activités, devis, envois),
 * notifications, historique, journaux de synchronisation et de tâches, événements Google non reliés,
 * envois de rapports. Ne touche JAMAIS : personnes, logements, réglages, secteurs, prestations, tarifs,
 * vitrine, ni la liste d'opposition à la prospection (obligation légale).
 */
final class PurgeEssais
{
    /** Tables effacées, dans l'ordre des dépendances, avec leur libellé. */
    public const TABLES = [
        'mission_checklist_item' => 'éléments de checklist',
        'mission_photo' => 'photos de fin de ménage',
        'incident' => 'problèmes signalés',
        'sync_log' => 'journaux de synchronisation Google',
        'cleaning_request' => 'missions',
        'devis_ligne' => 'lignes de devis',
        'devis' => 'devis',
        'lead_activity' => 'activités des prospects',
        'prospection_send' => 'envois de prospection',
        'lead' => 'prospects et demandes de la vitrine',
        'notification' => 'notifications',
        'activity_log' => 'historique',
        'google_unmatched_event' => 'événements Google non reliés',
        'owner_report_dispatch' => 'envois de rapports',
        'scheduled_task_run' => 'journaux des tâches planifiées',
        // Lot 11, partie 6 : messages en attente (e-mails d'essai pas encore partis), à vider aussi.
        'messenger_messages' => 'messages en attente d’envoi',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Transfert $transfert,
        #[Autowire('%app.mission_photos_dir%')]
        private readonly string $photosMissions,
        #[Autowire('%app.incident_photos_dir%')]
        private readonly string $photosIncidents,
    ) {
    }

    /** @return array<string, int> nombre de lignes par libellé (rien n'est écrit) */
    public function compter(): array
    {
        $out = [];
        foreach (self::TABLES as $table => $libelle) {
            $out[$libelle] = (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$this->db->quoteSingleIdentifier($table));
        }

        return $out;
    }

    /**
     * Vérifie la sauvegarde exigée : fichier hors du projet, non vide, de moins de 24 heures.
     *
     * @throws \InvalidArgumentException
     */
    public function verifierSauvegarde(?string $fichier): string
    {
        if (null === $fichier || '' === trim($fichier)) {
            throw new \InvalidArgumentException('Sauvegarde obligatoire : faites d\'abord une sauvegarde (pg_dump) hors du projet, puis indiquez-la avec --sauvegarde=CHEMIN.');
        }
        $chemin = $this->transfert->horsProjet($fichier);
        if (!is_file($chemin) || filesize($chemin) < 1024) {
            throw new \InvalidArgumentException('Sauvegarde introuvable ou vide : '.$chemin);
        }
        if (filemtime($chemin) < time() - 86400) {
            throw new \InvalidArgumentException('Sauvegarde trop ancienne (plus de 24 heures) : refaites-en une juste avant.');
        }

        return $chemin;
    }

    /**
     * Efface, tout ou rien, puis retire les fichiers photo des missions et problèmes effacés.
     *
     * @return array<string, int>
     */
    public function effacer(): array
    {
        $avant = $this->compter();
        $fichiers = array_merge(
            array_map(fn ($n) => $this->photosMissions.'/'.basename((string) $n), $this->db->fetchFirstColumn('SELECT filename FROM mission_photo')),
            array_map(fn ($n) => $this->photosIncidents.'/'.basename((string) $n), $this->db->fetchFirstColumn('SELECT photo FROM incident WHERE photo IS NOT NULL')),
        );
        $this->db->transactional(function (Connection $db): void {
            foreach (array_keys(self::TABLES) as $table) {
                $db->executeStatement('DELETE FROM '.$db->quoteSingleIdentifier($table));
            }
        });
        foreach ($fichiers as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }

        return $avant;
    }
}
