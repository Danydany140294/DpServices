<?php

namespace App\Service\Demo;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\CompanySettings;
use App\Entity\Devis;
use App\Entity\DevisLigne;
use App\Entity\Incident;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\LeadCategory;
use App\Entity\MissionChecklistItem;
use App\Entity\MissionPhoto;
use App\Entity\ModeleMessage;
use App\Entity\Notification;
use App\Entity\Property;
use App\Entity\Sector;
use App\Entity\User;
use App\Entity\Vitrine;
use App\Service\GoogleSyncService;
use App\Service\Mission\OverlapDetector;
use App\Service\Tarif\TarifCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données INVENTÉES de l'installation de démonstration (décision 1).
 * Noms, adresses, e-mails (domaine réservé .test) et téléphones (plage
 * fictive 06 39 98) ne correspondent à personne.
 *
 * Partie 4 (27/12/2026) : démo « vivante » pour un portfolio. Les trois rôles ont de quoi montrer :
 * plusieurs propriétaires et logements (métropole et La Réunion), missions passées, du jour et à venir,
 * checklists, photos de fin, « Votre logement est prêt », un problème signalé, des devis, des prospects,
 * des rapports, une vitrine publiée aux informations clairement fictives. Toutes les dates sont relatives
 * au jour de la remise à zéro. Photos (LOT 12) : une photo libre de droits différente par logement et des intérieurs
 * propres pour les fins de ménage (public/images/demo, voir public/images/demo/CREDITS.md), jamais un vrai logement.
 */
final class DemoDataSeeder
{
    /**
     * Session 4, point B8 : mêmes identifiants que l'ancienne démo (admin,
     * proprietaire1 à 3, menage1 et 2), sur un domaine réglable (DEMO_EMAIL_DOMAIN).
     * Par défaut, domaine réservé aux tests (.test), jamais une vraie adresse.
     */
    public const DEFAULT_DOMAIN = 'demo.test';
    public const ADMIN_EMAIL = 'admin@'.self::DEFAULT_DOMAIN;
    public const OWNER_EMAIL = 'proprietaire1@'.self::DEFAULT_DOMAIN;
    public const CLEANER_EMAIL = 'menage1@'.self::DEFAULT_DOMAIN;

    /** Nom affiché partout dans la démo : jamais celui de la vraie entreprise. */
    // LOT 12 (A3) : le nom affiché au visiteur de la démo. Que c'est une démo reste dit par le message et la page « À propos ».
    public const NOM_FICTIF = 'DP Services Sud';

    private const CHECKLIST = "Entrée : Sol aspiré et lavé\nCuisine : Plan de travail et évier\nCuisine : Électroménager essuyé\nSalle de bain : Douche et robinetterie\nSalle de bain : Serviettes propres\nChambre : Lits faits avec draps propres\nSéjour : Poussière et coussins";

    public static function isValidDomain(string $domain): bool
    {
        return 1 === preg_match('/^(?=.{3,100}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain);
    }

    /** Secteurs de la démo et leur fuseau (La Réunion : heure de l'île). */
    private const FUSEAUX = ['montpellier' => 'Europe/Paris', 'nimes' => 'Europe/Paris', 'la reunion' => 'Indian/Reunion'];

    /** @var array<string, list<array{int, int}>> créneaux réservés par agent : [début, fin[ en secondes */
    private array $occupe = [];

    private int $trajet = 0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        #[Autowire('%kernel.project_dir%/public/images/demo')]
        private readonly string $photosDemo,
        #[Autowire('%app.property_photos_dir%')]
        private readonly string $propertyDir,
        #[Autowire('%app.mission_photos_dir%')]
        private readonly string $missionDir,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, int> nombre d'éléments créés par type
     */
    public function seed(string $password, string $domain = self::DEFAULT_DOMAIN): array
    {
        $at = '@'.$domain;
        // Les tables viennent d'être vidées (identifiants réutilisés) : on oublie les objets en mémoire.
        $this->em->clear();
        // LOT 12 (partie 3) : l'horloge de l'application (fixée dans les tests), jamais l'heure système directement.
        $maintenant = $this->clock->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $this->occupe = [];

        $categories = [];
        foreach (['Conciergerie Airbnb' => 50, 'Gestion locative' => 30, 'Agence immobilière' => 20, 'Location saisonnière' => 25, 'Hôtellerie' => 35, 'Services immobiliers' => 15, 'Ménage professionnel' => 40, 'Ménage particulier' => 20] as $name => $bonus) {
            $c = (new LeadCategory())->setName($name)->setScoreBonus($bonus);
            $this->em->persist($c);
            $categories[] = $c;
        }

        $tarifs = [];
        foreach (TarifCatalog::entities() as $t) {
            $this->em->persist($t);
            $tarifs[(string) $t->getCode()] = $t;
        }

        foreach (self::FUSEAUX as $nom => $fuseau) {
            $this->em->persist(new Sector($nom, $fuseau));
        }

        // Prestations à planifier de la grille (durées décidées par le gérant), plus deux prestations courantes.
        $services = [];
        foreach (TarifCatalog::PRESTATIONS as $p) {
            $s = (new CleaningService())->setName($p['nom'])->setDuration($p['duree'] ?? 0)->setDureeAFixer(null === $p['duree'])->setChecklistTemplate(self::CHECKLIST);
            $this->em->persist($s);
            $services[$p['nom']] = $s;
        }
        foreach ([[GoogleSyncService::DEFAULT_SERVICE_NAME, 120], ['Check-in / Check-out', 30]] as [$name, $duration]) {
            $s = (new CleaningService())->setName($name)->setDuration($duration);
            $this->em->persist($s);
            $services[$name] = $s;
        }
        $seul = $services['Ménage seul — 45 à 65 m²'];
        $linge = $services['Ménage + linge — 45 à 65 m²'];
        $petit = $services['Ménage + linge — jusqu’à 45 m²'];
        $grand = $services['Ménage + linge — 65 à 90 m²'];
        $approfondi = $services['Ménage approfondi'];

        $settings = (new CompanySettings())->setName(self::NOM_FICTIF)->setPhone('06 39 98 01 00')->setEmail('contact'.$at)
            ->setAddress('1 rue de l’Exemple, 34000 Montpellier (adresse fictive)')->setTagline('Démonstration — entreprise fictive')
            ->setEmailSignature('L’équipe de démonstration')
            // LOT 12 : SIRET clairement fictif (que des zéros). Sans lui, la vitrine de la démo n’était pas publiée.
            ->setSiret('00000000000000')->setDefaultService($linge)->setTempsTrajetMinutes(15)
            ->setScoreReglages(['villes' => ['Montpellier', 'Nîmes']] + \App\Service\Acquisition\ReglagesScore::DEFAUT);
        $this->em->persist($settings);
        $this->trajet = 15;

        $admin = $this->user('admin'.$at, 'Alex', 'Démo', 'ROLE_ADMIN', null, $password, '0639980100');
        $owners = [
            $this->user('proprietaire1'.$at, 'Camille', 'Exemple', 'ROLE_OWNER', null, $password, '0639980101'),
            $this->user('proprietaire2'.$at, 'Hugo', 'Fictif', 'ROLE_OWNER', null, $password, '0639980102'),
            $this->user('proprietaire3'.$at, 'Nora', 'Inventée', 'ROLE_OWNER', null, $password, '0639980106'),
        ];
        $cleaners = [
            'montpellier' => $this->user('menage1'.$at, 'Léa', 'Test', 'ROLE_CLEANER', 'montpellier', $password, '0639980103'),
            'nimes' => $this->user('menage2'.$at, 'Yanis', 'Essai', 'ROLE_CLEANER', 'nimes', $password, '0639980104'),
            'la reunion' => $this->user('menage3'.$at, 'Maëlle', 'Démo', 'ROLE_CLEANER', 'la reunion', $password, '0639980105'),
        ];

        $photosLogement = $this->copierPhotos($this->propertyDir, 'demo-logement-');
        $properties = [];
        foreach ([
            ['Studio Écusson', 'Montpellier', 'montpellier', '#039be5', 0, $petit, 'studio'],
            ['T2 Antigone', 'Montpellier', 'montpellier', '#33b679', 0, $linge, 't2'],
            ['Villa des Pins', 'Nîmes', 'nimes', '#f4511e', 0, $grand, 'villa'],
            ['Mas des Oliviers', 'Nîmes', 'nimes', '#8e24aa', 1, $linge, 'mas'],
            ['Loft Port Marianne', 'Montpellier', 'montpellier', '#f6bf26', 1, $seul, 'loft'],
            ['Maison Garrigue', 'Nîmes', 'nimes', '#0b8043', 2, $grand, 'maison'],
            ['Case créole des Filaos', 'Saint-Paul (La Réunion)', 'la reunion', '#e67c73', 2, $linge, 'case-creole'],
        ] as $i => [$name, $city, $sector, $color, $ownerIndex, $service, $photo]) {
            $p = new Property();
            $p->setName($name)->setCity($city)->setSector($sector)->setColor($color)
                ->setAddress(sprintf('%d rue de l\'Exemple', 10 + $i))->setOwner($owners[$ownerIndex])
                ->setInstructions('Logement fictif de démonstration. Clés dans la boîte à clés (code inventé).')
                // Une photo par logement, jamais répétée (nom de fichier propre à ce lot : voir copierPhotos()).
                ->setPhoto($photosLogement['demo-logement-'.$photo.'.jpg']['nom'] ?? null);
            $this->em->persist($p);
            $properties[] = ['p' => $p, 'service' => $service];
        }

        // LOT 12 (partie 3) : dates recalculées à chaque remise à zéro, à l'heure du logement (fuseau de son secteur).
        // - Ménage non terminé : toujours à venir, jamais « en retard » (voir plusTot()). Seule exception, en journée :
        //   un ménage « en cours » pour Léa, commencé juste avant la remise à zéro.
        // - Léa a toujours un ménage à commencer dans la journée, sauf après 20 h (il est alors le lendemain à 11 h).
        // - Historique terminé et validé : dans le passé. Un seul « Contrôle en cours », fini dans les dernières heures.
        // - Jamais deux missions qui se gênent pour un même agent : durée et temps de trajet compris (placer()).
        $photosFin = $this->copierPhotos($this->missionDir, 'demo-fin-');
        $nFin = 0;
        $missions = 0;
        $paris = new \DateTimeZone('Europe/Paris');
        $n = $maintenant->setTimezone($paris);
        $h = (int) $n->format('G');
        $lea = $cleaners['montpellier'];
        [$studio, $t2, $villa, $loft] = [$properties[0]['p'], $properties[1]['p'], $properties[2]['p'], $properties[4]['p']];

        // Les ménages du jour d'abord : leurs heures sont fixées, les autres se rangent autour.
        $journee = $h >= 8 && $h < 20;
        $debutEnCours = $this->arrondi($n->modify('-30 minutes'));
        // Fait (« Votre logement est prêt ») : fini avant la remise à zéro, en journée (la veille si on est la nuit).
        $debutFaite = match (true) {
            $h >= 20 => $n->setTime(16, 0),
            $h < 11 => $n->modify('-1 day')->setTime(16, 0),
            default => $this->arrondi($debutEnCours->modify(sprintf('-%d minutes', $this->duree($petit) + $this->trajet + 15))),
        };
        $faite = $this->mission($studio, $petit, $this->placer($lea, $petit, $debutFaite, true), CleaningRequest::STATUS_COMPLETED, $cleaners, $maintenant);
        $finFaite = min($maintenant, $debutFaite->modify('+45 minutes'));
        $faite->setStartedAt($this->app($debutFaite))->setFinishedAt($this->app($finFaite))->setCompletedAt($this->app(min($maintenant, $finFaite->modify('+5 minutes'))));
        $this->checklist($faite, true);
        $this->photosFin($faite, $photosFin, 0, $nFin++);
        // Camille verra « Votre logement est prêt » pour ce ménage (et seulement celui-là).
        $faite->setOwnerReadyShownAt(null)->setOwnerPhotosSeenAt(null);
        ++$missions;
        if ($journee) {
            $enCours = $this->mission($t2, $linge, $this->placer($lea, $linge, $debutEnCours, true), CleaningRequest::STATUS_VALIDATED, $cleaners, $maintenant);
            $this->checklist($enCours, false, 3);
            $enCours->setStartedAt($this->app(min($maintenant, $debutEnCours->modify('+5 minutes'))));
            ++$missions;
        }
        // « Contrôle en cours » : un seul ménage, fini par Yanis dans les dernières heures, que l'admin doit valider.
        $debutControle = match (true) {
            $h >= 20 => $n->setTime(16, 30),
            $h < 11 => $n->modify('-1 day')->setTime(16, 30),
            default => $this->arrondi($n->modify(sprintf('-%d minutes', $this->duree($grand) + 45))),
        };
        $controle = $this->mission($villa, $grand, $this->placer($cleaners['nimes'], $grand, $debutControle, true), CleaningRequest::STATUS_AWAITING_VALIDATION, $cleaners, $maintenant);
        $finControle = min($maintenant->modify('-15 minutes'), $debutControle->modify(sprintf('+%d minutes', $this->duree($grand))));
        $controle->setStartedAt($this->app($debutControle))->setFinishedAt($this->app($finControle));
        $this->checklist($controle, true);
        $this->photosFin($controle, $photosFin, 0, $nFin++);
        ++$missions;
        // À commencer : dans la journée de Léa (le lendemain à 11 h après 20 h), après le ménage en cours et le trajet.
        $aFaire = $this->mission($loft, $seul, $this->placer($lea, $seul, $this->plusTot($maintenant, $paris)), CleaningRequest::STATUS_VALIDATED, $cleaners, $maintenant);
        $this->checklist($aFaire, false);
        $aFaire->setUrgent(true);
        ++$missions;

        // Missions de J-24 à J+20 : passées terminées (photos et checklist), futures validées ou en attente.
        $terminees = [];
        for ($day = -24; $day <= 20; $day += 2) {
            foreach ([0, 1] as $slot) {
                $l = $properties[(intdiv($day + 24, 2) + $slot * 3) % \count($properties)];
                $status = match (true) {
                    $day < 0 => CleaningRequest::STATUS_COMPLETED,
                    $day > 10 && $slot => CleaningRequest::STATUS_PENDING,
                    default => CleaningRequest::STATUS_VALIDATED,
                };
                $service = 0 === $day % 8 && $day < 0 ? $approfondi : $l['service'];
                $zone = new \DateTimeZone(self::FUSEAUX[(string) $l['p']->getSector()] ?? 'Europe/Paris');
                if ($day < 0) {
                    $souhait = $maintenant->setTimezone($zone)->setTime(0, 0)->modify(sprintf('%+d days', $day));
                } else {
                    $tot = $this->plusTot($maintenant, $zone);
                    $souhait = $tot->setTime(0, 0)->modify(sprintf('+%d days', $day));
                }
                $souhait = $souhait->setTime($slot ? 14 : 10, $slot ? 0 : 30);
                if ($day >= 0) {
                    $souhait = max($souhait, $tot);
                }
                $agent = CleaningRequest::STATUS_PENDING === $status ? null : ($cleaners[(string) $l['p']->getSector()] ?? null);
                $m = $this->mission($l['p'], $service, $this->placer($agent, $service, $souhait), $status, $cleaners, $maintenant);
                if (CleaningRequest::STATUS_COMPLETED === $status) {
                    $terminees[] = $m;
                    $this->checklist($m, true);
                    $this->photosFin($m, $photosFin, $day, $nFin++);
                }
                ++$missions;
            }
        }
        // Ménage de plus de 90 m² à venir : durée fixée par l'admin pour cette mission.
        $grandeMaison = $services['Ménage + linge — plus de 90 m²'];
        $tot = $this->plusTot($maintenant, $paris);
        $this->mission($properties[5]['p'], $grandeMaison, $this->placer($cleaners['nimes'], $grandeMaison, $tot->setTime(0, 0)->modify('+6 days')->setTime(9, 0), false, 210), CleaningRequest::STATUS_VALIDATED, $cleaners, $maintenant)->setDureeMinutes(210);
        ++$missions;

        // Un problème signalé par l'agent, en cours de traitement, et un autre réglé.
        $incident = (new Incident())->setMission($terminees[\count($terminees) - 1] ?? $faite)->setReporter($cleaners['nimes'])
            ->setType('missing')->setDescription('Plus que deux serviettes de bain propres (démonstration).');
        $this->em->persist($incident);
        $regle = (new Incident())->setMission($terminees[2] ?? $faite)->setReporter($cleaners['montpellier'])
            ->setType('breakage')->setDescription('Verre cassé sous l’évier (démonstration).')->setStatus(Incident::STATUS_RESOLVED)
            ->setResolutionNote('Verre remplacé par le propriétaire.')->setResolvedAt($maintenant->modify('-5 days'));
        $this->em->persist($regle);

        // Étape 2 (28/12/2026) : assez de prospects fictifs pour que chaque écran de l'acquisition soit vivant
        // (à faire aujourd'hui, étapes, relances en retard et du jour, devis en attente, clients gagnés, raisons de
        // perte, demande du site). Toutes les dates sont relatives à la remise à zéro : cohérentes à chaque fois.
        $jour = fn (int $n): \DateTime => \DateTime::createFromImmutable($maintenant->setTime(0, 0)->modify(sprintf('%+d days', $n)));
        $leads = [];
        foreach ([
            // [entreprise, ville, étape, origine, type, créé il y a (jours), relance (jours, null = aucune), prochaine action, raison de perte, échanges [type, résultat, il y a]]
            ['Conciergerie Azur Exemple', 'Montpellier', 'DISCUSSION', 'Google Places', Lead::TYPE_PROFESSIONAL, 20, 2, 'Envoyer le devis', null, [['MEETING', 'POSITIVE', 3]]],
            ['Clés du Sud (démo)', 'Nîmes', 'QUOTE_SENT', 'Google Places', Lead::TYPE_PROFESSIONAL, 25, null, null, null, [['CALL', 'POSITIVE', 12]]],
            ['Gestion Garrigue Fictive', 'Montpellier', 'CLIENT', 'Import Excel', Lead::TYPE_PROFESSIONAL, 40, null, null, null, [['MEETING', 'POSITIVE', 20]]],
            ['Séjours Camargue Démo', 'Nîmes', 'QUOTE_SENT', 'vitrine', Lead::TYPE_PROFESSIONAL, 28, null, null, null, [['EMAIL', null, 3]]],
            ['Hôtel du Test', 'Montpellier', 'TO_FOLLOW_UP', 'Google Places', Lead::TYPE_PROFESSIONAL, 18, -4, 'Rappeler', null, [['CALL', 'NO_ANSWER', 6]]],
            ['Agence Exemple Immo', 'Nîmes', 'CONTACTED', 'Import Excel', Lead::TYPE_PROFESSIONAL, 10, 0, 'Appeler', null, [['EMAIL', null, 3]]],
            ['Locations Cévennes Démo', 'Montpellier', 'LOST', 'Google Places', Lead::TYPE_PROFESSIONAL, 30, null, null, 'Ont déjà une équipe de ménage (fictif)', [['CALL', 'NEGATIVE', 10]]],
            ['Welcome Fictif', 'Nîmes', 'LOST', 'Import Excel', Lead::TYPE_PROFESSIONAL, 35, null, null, 'Trop cher pour leur budget (fictif)', [['MEETING', 'NEGATIVE', 14]]],
            ['Résidence des Pins (demande du site, fictive)', 'Montpellier', 'NEW', 'vitrine', Lead::TYPE_INDIVIDUAL, 1, null, null, null, []],
            ['Studios du Port Démo', 'Montpellier', 'NEW', 'Google Places', Lead::TYPE_PROFESSIONAL, 2, null, null, null, []],
            ['Mas des Oliviers Exemple', 'Nîmes', 'CLIENT', 'vitrine', Lead::TYPE_PROFESSIONAL, 50, null, null, null, [['CALL', 'POSITIVE', 30]]],
            ['Gîtes Pic Saint-Loup Démo', 'Montpellier', 'CONTACTED', 'Google Places', Lead::TYPE_PROFESSIONAL, 7, null, null, null, [['SMS', null, 5]]],
            ['Conciergerie et gestion de locations saisonnières du Grand Littoral méditerranéen (démo)', 'Montpellier', 'TO_FOLLOW_UP', 'Google Places', Lead::TYPE_PROFESSIONAL, 15, -1, 'Rappeler', null, [['CALL', 'CALLBACK', 3]]],
            ['Appart Hôtel Fictif', 'Nîmes', 'TO_FOLLOW_UP', 'Import Excel', Lead::TYPE_PROFESSIONAL, 12, 6, 'Relancer par e-mail', null, [['EMAIL', null, 2]]],
        ] as $i => [$company, $ville, $etape, $origine, $type, $cree, $relance, $action, $perte, $echanges]) {
            $lead = new Lead();
            $lead->setCompanyName($company)->setCity($ville)->setContactName(['Camille', 'Alex', 'Sam', 'Dominique', 'Charlie', 'Morgan', 'Lou'][$i % 7].' Exemple')
                ->setEmail(sprintf('contact%d@prospect-demo.test', $i))->setPhone(sprintf('06399802%02d', $i))
                ->setCategory($categories[$i % \count($categories)])->setProspectType($type)
                ->setStatus($etape)->setScore(30 + 4 * $i)->setSource($origine)
                ->setCreatedAt($maintenant->modify(sprintf('-%d days', $cree)))
                ->setNextFollowUp(null === $relance ? null : $jour($relance))->setNextAction($action)->setLostReason($perte);
            $this->em->persist($lead);
            foreach ($echanges as [$t, $resultat, $il_y_a]) {
                $this->em->persist((new LeadActivity())->setLead($lead)->setType($t)->setResult($resultat)
                    ->setNote('Échange fictif de démonstration.')->setActivityDate($maintenant->modify(sprintf('-%d days', $il_y_a))));
            }
            $leads[] = $lead;
        }

        // Deux modèles de messages fictifs (écran « Écrire un message »).
        $this->em->persist((new ModeleMessage())->setNom('Premier contact')->setCanal('email')->setObjet('Pour {entreprise}')
            ->setCorps("Bonjour {prenom},\n\nnous assurons le ménage des locations de courte durée à {ville}. Pouvons-nous en parler quelques minutes ?\n\n{signature}"));
        $this->em->persist((new ModeleMessage())->setNom('Relance devis')->setCanal('sms')
            ->setCorps('Bonjour {prenom}, avez-vous pu regarder notre devis ? {signature}'));

        // Quatre devis : brouillon, envoyé sans réponse depuis 9 jours, accepté, envoyé il y a 3 jours et bientôt expiré (prix recopiés de la grille, comme un vrai devis).
        $devis = 0;
        foreach ([[0, 'brouillon', ['menage_linge_65' => 4, 'checkin' => 4], 3, null], [1, 'envoye', ['menage_seul_45' => 8, 'consommables' => 1], 10, 9], [2, 'accepte', ['menage_linge_90' => 6, 'achat_simple' => 2], 25, 24], [3, 'envoye', ['menage_linge_65' => 2], 26, 3]] as [$li, $statut, $lignes, $creeIlYa, $envoyeIlYa]) {
            $d = (new Devis())->setLead($leads[$li])->setStatus($statut)->setCreatedAt($maintenant->modify(sprintf('-%d days', $creeIlYa)));
            if (null !== $envoyeIlYa) {
                $d->setSentAt($maintenant->modify(sprintf('-%d days', $envoyeIlYa)));
            }
            $total = 0.0;
            foreach ($lignes as $code => $qte) {
                $t = $tarifs[$code];
                $ligne = (new DevisLigne())->setTarifPrestation($t)->setQuantite($qte)->setPrixUnitaire((float) $t->getPrix())
                    ->setLibelle($t->getNom())->setUnite($t->getUnite())->setDescription($t->getDescription());
                $d->addDevisLigne($ligne);
                $this->em->persist($ligne);
                $total += $qte * (float) $t->getPrix();
            }
            // Partie 2 a : numéro, validité et logement, comme un devis fait dans l'application (base de démo vidée avant).
            $cree = $d->getCreatedAt() ?? $maintenant;
            $d->setNumero(sprintf('DEV-%s-%03d', $cree->format('Y'), $devis + 1))
                ->setValableJusquAu($cree->setTime(0, 0)->modify('+30 days'))
                ->setLogementAdresse('Adresse fictive de démonstration')->setLogementSurface([62, 38, 85, 45][$devis] ?? null);
            $d->setTotal($total);
            $this->em->persist($d);
            ++$devis;
        }

        // Vitrine publiée. LOT 12 (A3) : textes courts et neutres, sans « (exemple) » ni promesse inventée ; les mentions
        // (fictives, nécessaires pour publier) ne sont plus affichées sur la démo (page « À propos de cette démo »).
        $vitrine = (new Vitrine())->setTitre(self::NOM_FICTIF)
            ->setAccroche('Ménage et conciergerie pour locations de courte durée.')
            ->setPrestations([
                ['nom' => 'Ménage entre deux séjours', 'texte' => 'Le logement nettoyé entre le départ et l’arrivée des voyageurs.', 'prix' => 'à partir de 35 €'],
                ['nom' => 'Linge de maison', 'texte' => 'Draps et serviettes changés.', 'prix' => 'à partir de 40 €'],
                ['nom' => 'Petites interventions', 'texte' => 'Petits services sur place, sur demande.', 'prix' => 'à partir de 25 €'],
            ])
            ->setZoneCodesPostaux('34000, 34070, 30000')->setZoneTexte('Montpellier et Nîmes')
            ->setHoraires('Du lundi au samedi, 8 h – 19 h')->setDelaiReponse('sous 24 h')->setPourquoi(Vitrine::POURQUOI_PROPOSES)
            ->setEditeur(self::NOM_FICTIF.', société fictive')->setFormeCapital('Société fictive, sans capital')
            ->setRcs('Aucune immatriculation (démonstration)')->setDirecteurPublication('Alex Démo (personnage fictif)')
            ->setHebergeurNom('Hébergeur fictif')->setHebergeurAdresse('1 rue de l’Exemple, 00000 Démoville')->setHebergeurTelephone('06 39 98 01 99')
            ->setPubliee(true)->setUpdatedAt($maintenant);
        $this->em->persist($vitrine);

        foreach ([
            [$admin, Notification::TYPE_MISSION_AWAITING_VALIDATION, 'Villa des Pins : un ménage attend votre validation (démo).'],
            [$admin, Notification::TYPE_INCIDENT_REPORTED, 'Yanis a signalé un problème : linge manquant (démo).'],
            [$cleaners['montpellier'], Notification::TYPE_MISSION_ASSIGNED, 'Nouvelle mission assignée : Loft Port Marianne (démo).'],
            [$owners[0], Notification::TYPE_MISSION_COMPLETED, 'Studio Écusson : votre logement est prêt (démo).'],
        ] as [$recipient, $type, $message]) {
            $n = new Notification();
            $n->setRecipient($recipient)->setType($type)->setMessage($message);
            $this->em->persist($n);
        }

        $this->em->flush();

        return ['utilisateurs' => 1 + \count($owners) + \count($cleaners), 'logements' => \count($properties), 'missions' => $missions, 'prospects' => \count($leads), 'devis' => $devis];
    }

    /**
     * @param \DateTimeImmutable  $debut    heure prévue, dans le fuseau du logement
     * @param array<string, User> $cleaners
     */
    private function mission(Property $p, CleaningService $service, \DateTimeImmutable $debut, string $status, array $cleaners, \DateTimeImmutable $maintenant): CleaningRequest
    {
        $m = new CleaningRequest();
        $m->setProperty($p)->setService($service)
            ->setScheduledDate(new \DateTime($debut->format('Y-m-d')))
            ->setScheduledTime(new \DateTime($debut->format('H:i')))
            ->setStatus($status);
        if ($service->isDureeAFixer()) {
            $m->setDureeMinutes(240);
        }
        if (CleaningRequest::STATUS_PENDING !== $status) {
            $m->setAssignedCleaner($cleaners[(string) $p->getSector()] ?? null)
                ->setAssignedAt(\DateTime::createFromImmutable($this->app(min($maintenant->modify('-1 hour'), $debut->modify('-5 days')))));
        }
        if (CleaningRequest::STATUS_COMPLETED === $status) {
            $fin = $this->app($debut)->modify('+2 hours');
            // Ménages passés : l'ouverture « prêt » et les photos sont déjà vues (sinon tout s'afficherait d'un coup).
            $m->setStartedAt($fin->modify('-2 hours'))->setFinishedAt($fin)->setCompletedAt($fin->modify('+20 minutes'))
                ->setOwnerReadyShownAt($fin->modify('+1 hour'))->setOwnerPhotosSeenAt($fin->modify('+1 hour'));
        }
        $this->em->persist($m);

        return $m;
    }

    /**
     * LOT 12 : heure la plus tôt d'un ménage non terminé, dans le fuseau du logement. Le jour même, au plus tôt
     * dans une demi-heure (jamais avant 11 h : la nuit, à 0 h ou 6 h, c'est donc 11 h) ; après 20 h, le lendemain à 11 h.
     */
    private function plusTot(\DateTimeImmutable $maintenant, \DateTimeZone $zone): \DateTimeImmutable
    {
        $n = $maintenant->setTimezone($zone);
        $demain = $n->modify('+1 day')->setTime(11, 0);
        if ((int) $n->format('G') >= 20) {
            return $demain;
        }
        $tot = max($n->setTime(11, 0), $this->arrondi($n->modify('+44 minutes')));

        return $tot > $n->setTime(20, 30) ? $demain : $tot;
    }

    /** Arrondi au quart d'heure inférieur (même fuseau). */
    private function arrondi(\DateTimeImmutable $d): \DateTimeImmutable
    {
        return $d->setTime((int) $d->format('G'), intdiv((int) $d->format('i'), 15) * 15);
    }

    /** Durée prévue au planning, comme OverlapDetector (prestation, 240 min à fixer, 60 par défaut). */
    private function duree(CleaningService $s, ?int $duree = null): int
    {
        return $duree ?? ($s->isDureeAFixer() ? 240 : ($s->getDuration() ?: OverlapDetector::DEFAULT_MINUTES));
    }

    /**
     * LOT 12 : première heure libre pour l'agent à partir de l'heure souhaitée (pas de 30 min, au plus tard 20 h 30,
     * sinon le lendemain 10 h 30), réservée avec la durée et le temps de trajet. $fixe : heure imposée, juste réservée.
     */
    private function placer(?User $agent, CleaningService $s, \DateTimeImmutable $souhait, bool $fixe = false, ?int $duree = null): \DateTimeImmutable
    {
        $d = 60 * $this->duree($s, $duree);
        $t = 60 * $this->trajet;
        $debut = $souhait;
        $cle = null === $agent ? null : (string) $agent->getEmail();
        for ($essai = 0; null !== $cle && !$fixe && $essai < 500; ++$essai) {
            $a = $debut->getTimestamp();
            $libre = true;
            foreach ($this->occupe[$cle] ?? [] as [$x, $y]) {
                if ($a < $y + $t && $x < $a + $d + $t) {
                    $libre = false;
                    break;
                }
            }
            if ($libre) {
                break;
            }
            $debut = $debut->modify('+30 minutes');
            if ($debut > $debut->setTime(20, 30)) {
                $debut = $debut->modify('+1 day')->setTime(10, 30);
            }
        }
        if (null !== $cle) {
            $this->occupe[$cle][] = [$debut->getTimestamp(), $debut->getTimestamp() + $d];
        }

        return $debut;
    }

    /** Un instant dans le fuseau de l'application (Doctrine enregistre l'heure affichée, sans fuseau). */
    private function app(\DateTimeImmutable $d): \DateTimeImmutable
    {
        return $d->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function checklist(CleaningRequest $m, bool $tout, int $faits = 0): void
    {
        $m->setChecklistCopiedAt($this->clock->now());
        foreach (explode("\n", self::CHECKLIST) as $i => $ligne) {
            [$piece, $tache] = array_map('trim', explode(':', $ligne, 2));
            $item = new MissionChecklistItem($m, $piece, $tache, $i);
            if ($tout || $i < $faits) {
                $item->setDone(true, $m->getFinishedAt() ?? $this->clock->now());
            }
            $this->em->persist($item);
        }
    }

    /**
     * Deux photos de pièces propres par ménage, qui changent d'un ménage à l'autre (n : rang du ménage).
     *
     * @param array<string, array{nom: string, w: int, h: int, taille: int}> $photos
     */
    private function photosFin(CleaningRequest $m, array $photos, int $day, int $n): void
    {
        $pieces = [];
        foreach ($photos as $nom => $ph) {
            // demo-fin-<pièce>-<numéro>.jpg : la pièce enregistrée correspond à ce que montre la photo.
            if (1 === preg_match('/^demo-fin-(.+)-\d+\.jpg$/', $nom, $mm)) {
                $pieces[$mm[1]][] = $ph;
            }
        }
        if ([] === $pieces) {
            return;
        }
        ksort($pieces);
        $noms = array_keys($pieces);
        $libelles = ['chambre' => 'Chambre', 'cuisine' => 'Cuisine', 'salle-de-bain' => 'Salle de bain'];
        foreach ([0, 1] as $k) {
            $cle = $noms[($n + $k) % \count($noms)];
            $serie = $pieces[$cle];
            $ph = $serie[intdiv($n, \count($noms)) % \count($serie)];
            $this->em->persist(new MissionPhoto($m, $m->getAssignedCleaner(), $libelles[$cle] ?? ucfirst($cle), $ph['nom'], bin2hex(random_bytes(8)), $ph['w'], $ph['h'], $ph['taille'], $m->getFinishedAt() ?? $this->app($this->clock->now()->modify(sprintf('%+d days', $day)))));
        }
    }

    /**
     * Copie les photos de public/images/demo (libres de droits, déjà sans métadonnée) dont le nom commence par le préfixe.
     * Un fichier déjà présent n'est jamais remplacé (volume du serveur) : chaque nouvelle série porte donc de nouveaux
     * noms (LOT 12 : demo-logement-<type>.jpg et demo-fin-<pièce>-<n>.jpg, au lieu des anciens demo-logement-1.jpg…).
     *
     * @return array<string, array{nom: string, w: int, h: int, taille: int}> par nom de fichier
     */
    private function copierPhotos(string $dossier, string $prefixe): array
    {
        $out = [];
        if (!is_dir($dossier) && !@mkdir($dossier, 0o770, true) && !is_dir($dossier)) {
            return [];
        }
        $sources = glob($this->photosDemo.'/'.$prefixe.'*.jpg') ?: [];
        sort($sources);
        foreach ($sources as $source) {
            $nom = basename($source);
            if (!is_file($dossier.'/'.$nom) && !@copy($source, $dossier.'/'.$nom)) {
                continue;
            }
            $info = @getimagesize($dossier.'/'.$nom);
            $out[$nom] = ['nom' => $nom, 'w' => (int) ($info[0] ?? 1200), 'h' => (int) ($info[1] ?? 800), 'taille' => (int) filesize($dossier.'/'.$nom)];
        }

        return $out;
    }

    private function user(string $email, string $first, string $last, string $role, ?string $sector, string $password, string $phone): User
    {
        $u = new User();
        $u->setEmail($email)->setFirstname($first)->setLastname($last)->setRoles([$role])->setSector($sector)->setPhone($phone);
        $u->setPassword($this->hasher->hashPassword($u, $password));
        $this->em->persist($u);

        return $u;
    }
}
