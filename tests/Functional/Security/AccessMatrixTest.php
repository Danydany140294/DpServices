<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Entity\LeadActivity;
use App\Tests\Support\AppWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\RouterInterface;

/**
 * Matrice rôle × route : CHAQUE route de l'application y figure.
 * Ajouter une route sans la déclarer ici fait échouer testMatrixCoversEveryRoute().
 *
 * Pour chaque rôle non autorisé on vérifie le refus (redirection vers /login
 * pour un visiteur, 403 pour un utilisateur connecté). Pour un rôle autorisé
 * on vérifie, sur les routes GET, que la page s'affiche sans erreur ni refus.
 * Les routes POST autorisées sont couvertes par les tests CSRF et métier.
 */
final class AccessMatrixTest extends AppWebTestCase
{
    private const ANON = 'anon';
    private const ADMIN = 'ROLE_ADMIN';
    private const OWNER = 'ROLE_OWNER';
    private const CLEANER = 'ROLE_CLEANER';
    private const LOGGED = [self::ADMIN, self::OWNER, self::CLEANER];
    private const ALL = [self::ANON, self::ADMIN, self::OWNER, self::CLEANER];

    /**
     * route => [méthode testée, rôles autorisés].
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private static function matrix(): array
    {
        $a = [self::ADMIN];

        return [
            // Public
            'app_login' => ['GET', self::ALL],
            'app_home' => ['GET', self::ALL],
            'app_vitrine_mentions' => ['GET', self::ALL], // LOT 12 (A1) : publique si la vitrine est publiée, sinon connexion (aperçu admin), voir VitrineTest
            'app_vitrine_demo' => ['GET', self::ALL], // LOT 12 (A1) : démonstration seulement, 404 sur le vrai site
            'app_vitrine_quote' => ['POST', self::ALL], // LOT 8 : 404 si connecté ou vitrine non publiée, CSRF + limite, voir VitrineTest
            'app_install_guide' => ['GET', self::ALL], // LOT 9.3 : guide d'installation, sans donnée
            'app_google_webhook' => ['POST', self::ALL], // protégé par jeton, voir GoogleWebhookTest
            'app_health' => ['GET', self::ALL], // session 4, point B7 : public, limité par IP, voir HealthTest
            'app_brevo_sms_webhook' => ['POST', self::ALL], // session 4, point A4 : protégé par jeton (404 si non configuré), voir SmsStopTest
            'app_logout' => ['POST', self::ALL], // sans jeton : refusé, voir LogoutTest
            'app_activation' => ['GET', self::ALL], // jeton inconnu → 404, voir AccountActivationTest
            // Partie 4 : n'existent que sur la démonstration (404 ailleurs), voir DemoSiteTest.
            'app_demo_entrer' => ['POST', self::ALL],
            'app_robots' => ['GET', self::ALL],
            // Partie 2 b : connecté → renvoyé vers son tableau de bord ; jeton inconnu → 404 (PasswordResetTest).
            'app_forgot_password' => ['GET', self::ALL],
            'app_reset_password' => ['GET', self::ALL],
            'app_prospect_unsubscribe' => ['GET', self::ALL], // signature invalide → 404, voir ProspectionRulesTest
            // Tout utilisateur connecté
            'app_dashboard' => ['GET', self::LOGGED],
            'app_calendar' => ['GET', self::LOGGED],
            'app_calendar_events' => ['GET', self::LOGGED],
            'app_calendar_details' => ['GET', self::LOGGED], // + contrôle par mission, voir MissionVisibilityAndReminderTest
            'app_calendar_open' => ['POST', self::LOGGED],
            'app_notification_read' => ['POST', self::LOGGED],
            'app_notifications_read_all' => ['POST', self::LOGGED], // LOT 3 : seulement ses notifications (Lot3RulesTest)
            // Propriétaire
            'app_owner' => ['GET', [self::OWNER]],
            'app_owner_calendar' => ['GET', [self::OWNER]],
            'app_owner_properties' => ['GET', [self::OWNER]],
            'app_owner_requests' => ['GET', [self::OWNER]],
            'app_owner_request_new' => ['GET', [self::OWNER]],
            'app_owner_request_edit' => ['GET', [self::OWNER]],
            'app_owner_request_cancel' => ['POST', [self::OWNER]],
            'app_vitrine_preview' => ['GET', $a], // LOT 8
            'app_vitrine_edit' => ['GET', $a],
            'app_vitrine_pair_add' => ['POST', $a],
            'app_vitrine_pair_remove' => ['POST', $a],
            'app_guide_hide' => ['POST', self::LOGGED], // LOT 9.4 : jeton CSRF, ne touche que sa propre carte
            'app_guide_show' => ['POST', self::LOGGED],
            'app_owner_ready_seen' => ['POST', [self::OWNER]], // A3 ; jeton CSRF « pret_vu », ne marque que ses propres ménages (OwnerReadyTest)
            'app_owner_mission' => ['GET', [self::OWNER]], // LOT 5 ; autre propriétaire → 403, photos seulement après validation (OwnerSpaceTest)
            // Agent
            'app_cleaner' => ['GET', [self::CLEANER]],
            'app_cleaner_history' => ['GET', [self::CLEANER]],
            'app_cleaner_messages' => ['GET', [self::CLEANER]],
            'app_cleaner_profile' => ['GET', [self::CLEANER]],
            'app_cleaner_complete' => ['POST', [self::CLEANER]],
            'app_cleaner_start' => ['POST', [self::CLEANER]],
            'app_cleaner_incident' => ['GET', [self::CLEANER]],
            'app_cleaner_mission' => ['GET', [self::CLEANER]], // session 3, point 27 ; autre agent → 403 (AgentMissionSheetTest)
            // LOT 3 : checklist, photos, terminer, problème ; autre agent → 403 (Lot3RulesTest).
            'app_cleaner_checklist' => ['GET', [self::CLEANER]],
            'app_cleaner_photos' => ['GET', [self::CLEANER]],
            'app_cleaner_finish' => ['GET', [self::CLEANER]],
            'app_cleaner_mission_token' => ['GET', [self::CLEANER]],
            'app_cleaner_checklist_tick' => ['POST', [self::CLEANER]],
            'app_cleaner_checklist_comment' => ['POST', [self::CLEANER]], // partie 1 b : mêmes garde-fous que la coche, voir ChecklistPartie1Test
            'app_cleaner_photo_upload' => ['POST', [self::CLEANER]],
            'app_cleaner_photo_delete' => ['POST', [self::CLEANER]],
            'app_cleaner_problem' => ['GET', [self::CLEANER]],
            // Photo de fin : admin et agent de la mission ; le propriétaire seulement après validation de la fin (Lot3RulesTest).
            'app_mission_photo' => ['GET', [self::ADMIN, self::CLEANER]],
            'app_request_control' => ['GET', [self::ADMIN]],
            'app_admin_search' => ['GET', [self::ADMIN]], // session 3, point 20
            // Session 4, point A1 : rapports mensuels (le propriétaire n'a que les siens : pas d'identifiant dans l'adresse).
            'app_admin_reports' => ['GET', [self::ADMIN]],
            'app_admin_report_pdf' => ['GET', [self::ADMIN]],
            'app_admin_report_send' => ['POST', [self::ADMIN]],
            'app_owner_reports' => ['GET', [self::OWNER]],
            'app_owner_report_pdf' => ['GET', [self::OWNER]],
            // Administration
            'app_admin' => ['GET', $a],
            'app_logs' => ['GET', $a],
            'app_company_settings' => ['GET', $a],
            // Lot 2 : photos du site et secteurs (refus CSRF ensuite, voir SitePhotosTest et SectorAdminTest).
            'app_company_settings_photo_add' => ['POST', $a],
            'app_company_settings_photo_remove' => ['POST', $a],
            'app_sectors' => ['GET', $a],
            'app_sector_edit' => ['GET', $a],
            'app_sector_delete' => ['POST', $a],
            'app_incidents' => ['GET', $a],
            'app_personal_data' => ['GET', $a],
            'app_personal_data_export' => ['POST', $a],
            'app_personal_data_anonymize' => ['POST', $a], // sans case ni e-mail retapé : rien n'est fait (PersonalDataTest)
            'app_incident_status' => ['POST', $a],
            'app_incident_photo' => ['GET', [self::ADMIN, self::CLEANER]], // l'agent de la matrice est l'auteur ; un autre agent → 403 (IncidentReportTest)
            'app_sync_status' => ['GET', $a],
            'app_calendar_move' => ['POST', $a],
            'app_calendrier_deplacer' => ['POST', $a], // + jeton et MissionWorkflow, voir CalendrierPageTest
            'app_calendrier_fenetre' => ['GET', self::LOGGED], // + contrôle par mission (MissionVoter), voir CalendrierPageTest
            'app_requests' => ['GET', $a],
            'app_requests_pending' => ['GET', $a],
            'app_request_new' => ['GET', $a],
            'app_request_validate' => ['GET', $a],
            'app_request_validate_proposed' => ['POST', $a], // LOT 6 : jeton + revérification, voir AdminDashboardLot6Test
            'app_request_accept_modification' => ['POST', $a],
            'app_request_reject_modification' => ['POST', $a],
            'app_request_complete' => ['POST', $a],
            'app_request_cancel' => ['POST', $a],
            'app_request_reject_completion' => ['POST', $a],
            'app_request_times' => ['GET', $a],
            'app_services' => ['GET', $a],
            'app_service_new' => ['GET', $a],
            'app_service_edit' => ['GET', $a],
            'app_service_delete' => ['POST', $a],
            'app_tarifs' => ['GET', $a],
            'app_tarif_new' => ['GET', $a],
            'app_tarif_edit' => ['GET', $a],
            'app_tarif_toggle' => ['POST', $a],
            'app_properties' => ['GET', $a],
            'app_property_new' => ['GET', $a],
            'app_property_edit' => ['GET', $a],
            'app_property_delete' => ['POST', $a],
            'app_users' => ['GET', $a],
            'app_user_new' => ['GET', $a],
            'app_user_edit' => ['GET', $a],
            'app_user_toggle' => ['POST', $a],
            'app_user_delete' => ['POST', $a],
            'app_user_send_activation' => ['POST', $a],
            // Prospection et devis
            'app_acquisition' => ['GET', $a],
            'app_acquisition_dashboard' => ['GET', $a],
            'app_acquisition_a_faire' => ['GET', $a],
            'app_acquisition_chiffres' => ['GET', $a],
            'app_lead_donnees_export' => ['GET', $a],
            'app_lead_donnees_effacer' => ['POST', $a],
            'app_donnees_conservation' => ['GET', $a],
            'app_admin_mise_en_ligne' => ['GET', $a],
            'app_admin_mise_en_ligne_page' => ['GET', $a],
            'app_score_reglages' => ['GET', $a],
            'app_score_reglages_save' => ['POST', $a],
            'app_score_apercu' => ['GET', $a],
            'app_lead_doublons' => ['GET', $a],
            'app_lead_fusion_apercu' => ['GET', $a],
            'app_lead_fusion' => ['POST', $a],
            'app_leads' => ['GET', $a],
            'app_lead_new' => ['GET', $a],
            'app_lead_search' => ['GET', $a],
            'app_leads_kanban' => ['GET', $a],
            'app_lead_show' => ['GET', $a],
            'app_lead_edit' => ['GET', $a],
            'app_lead_import' => ['POST', $a],
            'app_leads_rescore_all' => ['POST', $a],
            'app_lead_summarize' => ['POST', $a],
            'app_lead_ai_suggest' => ['POST', $a],
            'app_lead_convert' => ['POST', $a],
            'app_lead_convert_apercu' => ['GET', $a],
            'app_modeles' => ['GET', $a],
            'app_modeles_enregistrer' => ['POST', $a],
            'app_modeles_supprimer' => ['POST', $a],
            'app_modeles_apercu' => ['GET', $a],
            'app_modeles_nouveau' => ['GET', $a],
            'app_modeles_modifier' => ['GET', $a],
            'app_conservation_prospects' => ['GET', $a],
            'app_conservation_prospects_save' => ['POST', $a],
            'app_lead_kanban_status' => ['POST', $a],
            'app_lead_status' => ['POST', $a],
            'app_lead_activity_new' => ['GET', $a],
            'app_lead_activity_delete' => ['POST', $a],
            'app_lead_notes' => ['POST', $a],
            'app_lead_export_excel' => ['GET', $a],
            'app_lead_import_file' => ['GET', $a],
            'app_lead_email' => ['GET', $a],
            'app_lead_sms' => ['GET', $a],
            'app_lead_group_email' => ['GET', $a],
            'app_lead_do_not_contact' => ['POST', $a],
            'app_prospection_journal' => ['GET', $a],
            'app_lead_import_confirm' => ['POST', $a],
            'app_lead_import_report' => ['GET', $a],
            'devis_nouveau' => ['GET', $a],
            'devis_liste' => ['GET', $a],
            'devis_apercu' => ['GET', $a],
            'devis_pdf' => ['GET', $a],
            'devis_envoyer' => ['POST', $a],
            'devis_accepter' => ['POST', $a],
            'devis_refuser' => ['POST', $a],
            'devis_relances_arreter' => ['POST', $a], // session 4, point A2
        ];
    }

    public static function routes(): iterable
    {
        foreach (array_keys(self::matrix()) as $route) {
            yield $route => [$route];
        }
    }

    public function testMatrixCoversEveryRoute(): void
    {
        $router = static::getContainer()->get(RouterInterface::class);
        $actual = array_filter(
            array_keys($router->getRouteCollection()->all()),
            static fn (string $name) => !str_starts_with($name, '_'),
        );
        sort($actual);
        $declared = array_keys(self::matrix());
        sort($declared);

        self::assertSame([], array_values(array_diff($actual, $declared)), 'Routes absentes de la matrice d\'accès');
        self::assertSame([], array_values(array_diff($declared, $actual)), 'Routes de la matrice qui n\'existent plus');
    }

    protected function tearDown(): void
    {
        // Photo de problème créée pour la ligne app_incident_photo : jamais laissée sur le disque.
        @unlink((string) static::getContainer()->getParameter('app.incident_photos_dir').'/matrice.png');
        parent::tearDown();
    }

    #[DataProvider('routes')]
    public function testRouteAccess(string $route): void
    {
        [$method, $allowed] = self::matrix()[$route];
        $users = [
            self::ADMIN => $this->createUser(self::ADMIN),
            self::OWNER => $owner = $this->createUser(self::OWNER),
            self::CLEANER => $cleaner = $this->createUser(self::CLEANER),
        ];
        $property = $this->createProperty($owner);
        $mission = $this->createMission($property, $cleaner, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $lead = $this->createLead();
        $lead2 = $this->createLead();
        $modele = (new \App\Entity\ModeleMessage())->setNom('Modèle fictif')->setCorps('Bonjour');
        $this->em->persist($modele);
        $this->em->flush();
        $devis = $this->createDevis($lead);
        $service = $this->createService();
        $activity = (new LeadActivity())->setType('CALL')->setActivityDate(new \DateTimeImmutable())->setLead($lead);
        $this->em->persist($activity);
        // Partie 2 f : mission validée de l'agent (signalement) et problème avec photo.
        $validated = $this->createMission($property, $cleaner, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $photoDir = (string) static::getContainer()->getParameter('app.incident_photos_dir');
        if (!is_dir($photoDir)) {
            mkdir($photoDir, 0777, true);
        }
        $img = imagecreatetruecolor(2, 2);
        imagepng($img, $photoDir.'/matrice.png');
        $incident = (new \App\Entity\Incident())->setMission($validated)->setReporter($cleaner)->setDescription('test')->setPhoto('matrice.png');
        $this->em->persist($incident);
        // LOT 3 : une photo de fin sur la mission validée de l'agent.
        $missionDir = (string) static::getContainer()->getParameter('app.mission_photos_dir');
        if (!is_dir($missionDir)) {
            mkdir($missionDir, 0777, true);
        }
        imagejpeg($img, $missionDir.'/matrice.jpg');
        $finPhoto = new \App\Entity\MissionPhoto($validated, $cleaner, null, 'matrice.jpg', 'matrice-1', 2, 2, 100, new \DateTimeImmutable());
        $this->em->persist($finPhoto);
        $notifications = [];
        foreach ($users as $role => $user) {
            $notifications[$role] = $this->createNotification($user);
        }
        $this->em->flush();

        $ids = [
            'mission' => $mission->getId(), 'lead' => $lead->getId(), 'lead2' => $lead2->getId(), 'modele' => $modele->getId(), 'devis' => $devis->getId(),
            'service' => $service->getId(), 'property' => $property->getId(), 'user' => $owner->getId(),
            'activity' => $activity->getId(), 'validated' => $validated->getId(), 'incident' => $incident->getId(), 'photo' => $finPhoto->getId(),
            'sector' => $this->em->getRepository(\App\Entity\Sector::class)->findOneBy(['name' => 'Nimes'])?->getId(),
            'tarif' => $this->createTarif()->getId(),
        ];

        foreach ([self::ANON, self::ADMIN, self::OWNER, self::CLEANER] as $role) {
            if (self::ANON !== $role) {
                $this->login($users[$role]);
            }
            $url = $this->url($route, $ids, self::ANON === $role ? 0 : $notifications[$role]->getId());
            $this->client->request($method, $url);
            $response = $this->client->getResponse();
            $status = $response->getStatusCode();
            $location = (string) $response->headers->get('Location');
            $label = sprintf('%s %s en tant que %s', $method, $url, $role);

            self::assertLessThan(500, $status, $label.' : erreur serveur');

            if (in_array($role, $allowed, true)) {
                if ('GET' === $method) {
                    self::assertNotSame(403, $status, $label.' : refus inattendu');
                    // La déconnexion renvoie logiquement vers /login.
                    self::assertFalse('app_logout' !== $route && self::ANON !== $role && str_ends_with($location, '/login'), $label.' : renvoyé vers la connexion');
                    if (!in_array($route, ['app_activation', 'app_prospect_unsubscribe', 'app_reset_password', 'app_robots', 'app_vitrine_demo'], true)) {
                        self::assertNotSame(404, $status, $label.' : page introuvable');
                    }
                }
                continue;
            }

            if (self::ANON === $role) {
                self::assertTrue(302 === $status && str_ends_with($location, '/login'), $label.' : un visiteur doit être renvoyé vers /login (reçu '.$status.' '.$location.')');
            } else {
                self::assertSame(403, $status, $label.' : accès devait être refusé');
            }
        }
    }

    private function url(string $route, array $ids, int $notificationId): string
    {
        $params = match ($route) {
            'app_owner_request_edit', 'app_owner_request_cancel', 'app_owner_mission', 'app_cleaner_complete', 'app_cleaner_start', 'app_calendar_move',
            'app_calendar_details', 'app_calendar_open',
            'app_request_validate', 'app_request_accept_modification', 'app_request_reject_modification',
            'app_request_complete', 'app_request_cancel', 'app_request_reject_completion', 'app_request_times' => ['id' => $ids['mission']],
            'app_cleaner_incident', 'app_cleaner_mission', 'app_cleaner_checklist', 'app_cleaner_photos', 'app_cleaner_finish', 'app_cleaner_photo_upload', 'app_cleaner_mission_token' => ['id' => $ids['validated']],
            'app_cleaner_checklist_tick', 'app_cleaner_checklist_comment' => ['id' => $ids['validated'], 'item' => 1],
            'app_cleaner_photo_delete' => ['id' => $ids['validated'], 'photo' => $ids['photo']],
            'app_mission_photo' => ['id' => $ids['photo']],
            'app_request_control' => ['id' => $ids['mission']],
            'app_request_validate_proposed' => ['id' => $ids['mission'], 'agent' => $ids['user']],
            'app_calendrier_fenetre', 'app_calendrier_deplacer' => ['id' => $ids['validated']],
            'app_personal_data', 'app_personal_data_export', 'app_personal_data_anonymize' => ['id' => $ids['user']],
            'app_incident_status', 'app_incident_photo' => ['id' => $ids['incident']],
            'app_service_edit', 'app_service_delete' => ['id' => $ids['service']],
            'app_tarif_edit', 'app_tarif_toggle' => ['id' => $ids['tarif']],
            'app_demo_entrer' => ['role' => 'admin'],
            'app_sector_edit', 'app_sector_delete' => ['id' => $ids['sector']],
            'app_company_settings_photo_remove' => ['nom' => str_repeat('0', 32)],
            'app_property_edit', 'app_property_delete' => ['id' => $ids['property']],
            'app_user_edit', 'app_user_toggle', 'app_user_delete', 'app_user_send_activation' => ['id' => $ids['user']],
            'app_activation', 'app_reset_password' => ['token' => str_repeat('a', 43)],
            'app_prospect_unsubscribe' => ['id' => 1, 'sig' => str_repeat('0', 16)],
            'app_lead_show', 'app_lead_edit', 'app_lead_summarize', 'app_lead_ai_suggest', 'app_lead_convert', 'app_lead_convert_apercu',
            'app_lead_kanban_status', 'app_lead_activity_new', 'app_lead_notes', 'app_lead_email', 'app_lead_sms', 'app_lead_do_not_contact', 'app_lead_doublons', 'app_lead_donnees_export', 'app_lead_donnees_effacer' => ['id' => $ids['lead']],
            'app_lead_fusion_apercu', 'app_lead_fusion' => ['id' => $ids['lead'], 'autre' => $ids['lead2']],
            'app_lead_status' => ['id' => $ids['lead'], 'status' => 'CONTACTED'],
            'app_modeles_supprimer', 'app_modeles_modifier' => ['id' => $ids['modele']],
            'app_modeles_apercu' => ['id' => $ids['modele'], 'lead' => $ids['lead']],
            'app_lead_activity_delete' => ['id' => $ids['lead'], 'activityId' => $ids['activity']],
            'devis_nouveau', 'devis_liste' => ['leadId' => $ids['lead']],
            'devis_apercu', 'devis_pdf', 'devis_envoyer', 'devis_accepter', 'devis_refuser', 'devis_relances_arreter' => ['id' => $ids['devis']],
            'app_notification_read' => ['id' => $notificationId ?: 1],
            'app_admin_report_pdf', 'app_admin_report_send' => ['id' => $ids['user'], 'month' => (new \DateTimeImmutable('first day of last month'))->format('Y-m')],
            'app_owner_report_pdf' => ['month' => (new \DateTimeImmutable('first day of last month'))->format('Y-m')],
            default => [],
        };

        return static::getContainer()->get(RouterInterface::class)->generate($route, $params);
    }
}
