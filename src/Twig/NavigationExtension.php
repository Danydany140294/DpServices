<?php

namespace App\Twig;

use App\Repository\IncidentRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Lot 2 : navigation des 3 rôles, définie à UN seul endroit (menu latéral, rail iPad,
 * volet du menu et barre du bas la lisent tous). Les liens ne montrent que les pages
 * auxquelles le rôle a déjà droit : aucune règle d'accès ne change ici.
 */
final class NavigationExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requests,
        private readonly IncidentRepository $incidents,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('navigation', $this->navigation(...))];
    }

    /**
     * @return array{espace: string, classe: string, libelle: string, accueil: string, groupes: list<array{titre: ?string, liens: list<array<string, mixed>>}>, bas: list<array<string, mixed>>, rail: list<array<string, mixed>>, barre: string}|null
     */
    public function navigation(): ?array
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            $nav = $this->admin();
        } elseif ($this->security->isGranted('ROLE_OWNER')) {
            $nav = $this->proprietaire();
        } elseif ($this->security->isGranted('ROLE_CLEANER')) {
            $nav = $this->agent();
        } else {
            return null;
        }
        $route = (string) $this->requests->getCurrentRequest()?->attributes->get('_route', '');
        $actif = static function (array $lien) use ($route): array {
            $lien['actif'] = \in_array($route, $lien['routes'], true)
                || [] !== array_filter($lien['prefixes'] ?? [], static fn (string $p): bool => str_starts_with($route, $p));

            return $lien;
        };
        foreach ($nav['groupes'] as $g => $groupe) {
            $nav['groupes'][$g]['liens'] = array_map($actif, $groupe['liens']);
        }
        $nav['bas'] = array_map($actif, $nav['bas']);
        $nav['rail'] = array_map($actif, $nav['rail']);

        return $nav;
    }

    /** @param list<string> $prefixes */
    private static function lien(string $route, string $libelle, string $icone, array $prefixes = [], ?string $court = null, int $compte = 0): array
    {
        return ['route' => $route, 'routes' => [$route], 'prefixes' => $prefixes, 'libelle' => $libelle, 'court' => $court ?? $libelle, 'icone' => $icone, 'compte' => $compte];
    }

    private function agent(): array
    {
        $missions = self::lien('app_cleaner', 'Mes missions', 'maison', ['app_cleaner_mission', 'app_cleaner_checklist', 'app_cleaner_photos', 'app_cleaner_finish'], 'Missions');
        // LOT 3 : « Problème », onglet normal de la barre du bas (assistant en 3 étapes).
        $probleme = self::lien('app_cleaner_problem', 'Signaler un problème', 'alerte', ['app_cleaner_incident'], 'Problème');
        $calendrier = self::lien('app_calendar', 'Calendrier', 'calendrier');
        $historique = self::lien('app_cleaner_history', 'Historique', 'historique');
        $messages = self::lien('app_cleaner_messages', 'Messages', 'message');
        $profil = self::lien('app_cleaner_profile', 'Profil', 'utilisateur');

        return [
            'espace' => 'agent', 'classe' => 'espace-agent clair', 'libelle' => 'Espace agent', 'accueil' => 'app_cleaner', 'barre' => 'pilule',
            'groupes' => [['titre' => null, 'liens' => [$missions, $calendrier, $probleme, $historique, $messages, $profil]]],
            'bas' => [$missions, $calendrier, $probleme, $messages],
            'rail' => [$missions, $calendrier, $probleme, $historique, $messages, $profil],
        ];
    }

    private function proprietaire(): array
    {
        $accueil = self::lien('app_owner', 'Mon espace', 'maison', [], 'Accueil');
        $demandes = self::lien('app_owner_requests', 'Mes demandes', 'liste', ['app_owner_request'], 'Demandes');
        $logements = self::lien('app_owner_properties', 'Mes logements', 'batiment', [], 'Logements');
        $calendrier = self::lien('app_owner_calendar', 'Calendrier', 'calendrier');
        $rapports = self::lien('app_owner_reports', 'Mes rapports', 'document', ['app_owner_report'], 'Rapports');

        return [
            'espace' => 'proprio', 'classe' => 'espace-proprio sombre', 'libelle' => 'Espace propriétaire', 'accueil' => 'app_owner', 'barre' => 'ancree',
            'groupes' => [['titre' => null, 'liens' => [$accueil, $demandes, $logements, $calendrier, $rapports]]],
            'bas' => [$accueil, $demandes, $logements, $calendrier],
            'rail' => [$accueil, $demandes, $logements, $calendrier, $rapports],
        ];
    }

    private function admin(): array
    {
        $problemes = $this->incidents->countUnresolved();
        $tableau = self::lien('app_admin', 'Tableau de bord', 'graphique', ['app_admin_search'], 'Tableau');
        $demandes = self::lien('app_requests', 'Demandes', 'liste', ['app_request'], 'Demandes');
        $calendrier = self::lien('app_calendar', 'Calendrier', 'calendrier');
        $incidents = self::lien('app_incidents', 'Problèmes', 'alerte', ['app_incident'], 'Problèmes', $problemes);

        return [
            'espace' => 'admin', 'classe' => 'espace-admin clair', 'libelle' => 'Espace administrateur', 'accueil' => 'app_admin', 'barre' => 'ancree',
            'groupes' => [
                ['titre' => 'Pilotage', 'liens' => [$tableau, $demandes, $calendrier, $incidents]],
                ['titre' => 'Gestion', 'liens' => [
                    self::lien('app_users', 'Utilisateurs', 'utilisateurs', ['app_user', 'app_personal_data'], 'Comptes'),
                    self::lien('app_properties', 'Logements', 'batiment', ['app_propert']),
                    self::lien('app_services', 'Prestations', 'eclat', ['app_service']),
                    self::lien('app_tarifs', 'Tarifs des devis', 'euro', ['app_tarif'], 'Tarifs'),
                    self::lien('app_admin_reports', 'Rapports', 'document', ['app_admin_report']),
                ]],
                ['titre' => 'Acquisition', 'liens' => [
                    self::lien('app_acquisition', 'Acquisition', 'cible', ['app_acquisition', 'app_lead', 'devis_', 'app_prospection', 'app_modeles']),
                ]],
                ['titre' => 'Réglages', 'liens' => [
                    self::lien('app_company_settings', 'Paramètres', 'reglages', ['app_company_settings', 'app_vitrine_', 'app_conservation_prospects'], 'Réglages'),
                    self::lien('app_admin_mise_en_ligne_page', 'Mise en ligne', 'liste-coche'),
                    self::lien('app_sectors', 'Secteurs et fuseaux', 'lieu', ['app_sector'], 'Secteurs'),
                    self::lien('app_logs', 'Historique', 'historique'),
                    self::lien('app_sync_status', 'Synchronisation', 'rafraichir'),
                ]],
            ],
            'bas' => [$tableau, $demandes, $calendrier, $incidents],
            'rail' => [$tableau, $demandes, $calendrier, $incidents],
        ];
    }
}
