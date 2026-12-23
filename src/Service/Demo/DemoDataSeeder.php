<?php

namespace App\Service\Demo;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\Lead;
use App\Entity\LeadCategory;
use App\Entity\Notification;
use App\Entity\Property;
use App\Entity\User;
use App\Service\GoogleSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données INVENTÉES de l'installation de démonstration (décision 1).
 * Noms, adresses, e-mails (domaine réservé .test) et téléphones (plage
 * fictive 06 39 98) ne correspondent à personne.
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

    public static function isValidDomain(string $domain): bool
    {
        return 1 === preg_match('/^(?=.{3,100}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain);
    }

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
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

        $categories = [];
        foreach (['Conciergerie Airbnb' => 50, 'Gestion locative' => 30, 'Agence immobilière' => 20, 'Location saisonnière' => 25, 'Hôtellerie' => 35, 'Services immobiliers' => 15, 'Ménage professionnel' => 40, 'Ménage particulier' => 20] as $name => $bonus) {
            $c = (new LeadCategory())->setName($name)->setScoreBonus($bonus);
            $this->em->persist($c);
            $categories[] = $c;
        }

        foreach (\App\Service\Tarif\TarifCatalog::entities() as $t) {
            $this->em->persist($t);
        }

        $services = [];
        foreach ([[GoogleSyncService::DEFAULT_SERVICE_NAME, 120], ['Ménage approfondi', 240], ['Check-in / Check-out', 30]] as [$name, $duration]) {
            $s = (new CleaningService())->setName($name)->setDuration($duration);
            $this->em->persist($s);
            $services[] = $s;
        }

        $admin = $this->user('admin'.$at, 'Alex', 'Démo', 'ROLE_ADMIN', null, $password, '0639980100');
        $owners = [
            $this->user('proprietaire1'.$at, 'Camille', 'Exemple', 'ROLE_OWNER', null, $password, '0639980101'),
            $this->user('proprietaire2'.$at, 'Hugo', 'Fictif', 'ROLE_OWNER', null, $password, '0639980102'),
            $this->user('proprietaire3'.$at, 'Nora', 'Inventée', 'ROLE_OWNER', null, $password, '0639980106'),
        ];
        $cleaners = [
            $this->user('menage1'.$at, 'Léa', 'Test', 'ROLE_CLEANER', 'montpellier', $password, '0639980103'),
            $this->user('menage2'.$at, 'Yanis', 'Essai', 'ROLE_CLEANER', 'nimes', $password, '0639980104'),
        ];

        $properties = [];
        foreach ([
            ['Studio Écusson', 'Montpellier', 'montpellier', '#039be5', 0],
            ['T2 Antigone', 'Montpellier', 'montpellier', '#33b679', 0],
            ['Villa des Pins', 'Nîmes', 'nimes', '#f4511e', 0],
            ['Mas des Oliviers', 'Nîmes', 'nimes', '#8e24aa', 1],
            ['Loft Port Marianne', 'Montpellier', 'montpellier', '#f6bf26', 2],
            ['Maison Garrigue', 'Nîmes', 'nimes', '#0b8043', 2],
        ] as $i => [$name, $city, $sector, $color, $ownerIndex]) {
            $p = new Property();
            $p->setName($name)->setCity($city)->setSector($sector)->setColor($color)
                ->setAddress(sprintf('%d rue de l\'Exemple', 10 + $i))->setOwner($owners[$ownerIndex]);
            $this->em->persist($p);
            $properties[] = $p;
        }

        // Missions de J-20 à J+20 : passées terminées, une à valider, futures validées ou en attente.
        $missions = 0;
        for ($day = -20; $day <= 20; $day += 2) {
            foreach ([0, 1] as $slot) {
                $property = $properties[($day + 20 + $slot) % count($properties)];
                $cleaner = 'nimes' === $property->getSector() ? $cleaners[1] : $cleaners[0];
                $status = match (true) {
                    $day < -2 => CleaningRequest::STATUS_COMPLETED,
                    $day < 0 => CleaningRequest::STATUS_AWAITING_VALIDATION,
                    $day > 10 && $slot => CleaningRequest::STATUS_PENDING,
                    default => CleaningRequest::STATUS_VALIDATED,
                };
                $m = new CleaningRequest();
                $m->setProperty($property)->setService($services[$day % 6 ? 0 : 1])
                    ->setScheduledDate(new \DateTime(sprintf('%+d days', $day)))
                    ->setScheduledTime(new \DateTime($slot ? '14:00' : '10:30'))
                    ->setStatus($status);
                if (CleaningRequest::STATUS_PENDING !== $status) {
                    $m->setAssignedCleaner($cleaner)->setAssignedAt(new \DateTime(sprintf('%+d days', $day - 5)));
                }
                $this->em->persist($m);
                ++$missions;
            }
        }

        $leads = 0;
        foreach (['Conciergerie Azur Exemple', 'Clés du Sud (démo)', 'Gestion Garrigue Fictive', 'Séjours Camargue Démo', 'Hôtel du Test', 'Agence Exemple Immo', 'Locations Cévennes Démo', 'Welcome Fictif'] as $i => $company) {
            $lead = new Lead();
            $lead->setCompanyName($company)->setCity($i % 2 ? 'Nîmes' : 'Montpellier')
                ->setEmail(sprintf('contact%d@prospect-demo.test', $i))->setPhone(sprintf('06399802%02d', $i))
                ->setCategory($categories[$i % count($categories)])->setProspectType(Lead::TYPE_PROFESSIONAL)
                ->setStatus(Lead::STATUSES[$i % count(Lead::STATUSES)])->setScore(30 + 8 * $i)->setSource('Démo');
            $this->em->persist($lead);
            ++$leads;
        }

        foreach ([[$admin, 'Une mission attend votre validation (démo).'], [$cleaners[0], 'Nouvelle mission assignée : Studio Écusson (démo).']] as [$recipient, $message]) {
            $n = new Notification();
            $n->setRecipient($recipient)->setType(Notification::TYPE_MISSION_ASSIGNED)->setMessage($message);
            $this->em->persist($n);
        }

        $this->em->flush();

        return ['utilisateurs' => 1 + count($owners) + count($cleaners), 'logements' => count($properties), 'missions' => $missions, 'prospects' => $leads];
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
