<?php

namespace App\Tests\Support;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\Notification;
use App\Entity\Property;
use App\Entity\TarifPrestation;
use App\Entity\User;
use App\Service\Google\SimulatedCalendarGateway;
use App\Service\Sms\SimulatedSmsSender;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Base des tests fonctionnels. Chaque test tourne dans une transaction
 * annulée à la fin (DAMA), sur la base dp_services_test uniquement.
 */
abstract class AppWebTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $dbName = $this->em->getConnection()->getDatabase();
        if (!str_ends_with((string) $dbName, '_test')) {
            self::fail(sprintf('Base inattendue "%s" : les tests exigent une base suffixée _test.', $dbName));
        }

        // Compteurs de tentatives de connexion remis à zéro : chaque test part propre.
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->sms()->reset();
        $this->calendar()->reset();
    }

    protected function sms(): SimulatedSmsSender
    {
        return static::getContainer()->get(SimulatedSmsSender::class);
    }

    protected function calendar(): SimulatedCalendarGateway
    {
        return static::getContainer()->get(SimulatedCalendarGateway::class);
    }

    // ---------- Fabriques ----------

    protected function createUser(string $role, array $o = []): User
    {
        $n = ++self::$seq;
        $user = new User();
        $user->setEmail($o['email'] ?? sprintf('user%d-%s@example.test', $n, strtolower(str_replace('ROLE_', '', $role))));
        $user->setRoles($role === 'ROLE_USER' ? [] : [$role]);
        $user->setFirstname($o['firstname'] ?? 'Prenom'.$n);
        $user->setLastname($o['lastname'] ?? 'Nom'.$n);
        $user->setPhone($o['phone'] ?? '0639980000');
        $user->setSector($o['sector'] ?? null);
        // Mot de passe haché inutilisable : les tests se connectent via loginUser().
        $user->setPassword($o['password'] ?? '$2y$04$invalidinvalidinvalidinvalidinvalidinvalidinvalidinv');
        if (isset($o['active']) && method_exists($user, 'setActive')) {
            $user->setActive($o['active']);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    protected function createProperty(User $owner, array $o = []): Property
    {
        $n = ++self::$seq;
        $p = new Property();
        $p->setName($o['name'] ?? 'Logement '.$n);
        $p->setColor($o['color'] ?? '#039be5');
        $p->setCity($o['city'] ?? 'Montpellier');
        $p->setSector(array_key_exists('sector', $o) ? $o['sector'] : 'montpellier');
        $p->setAddress($o['address'] ?? '1 rue Fictive');
        $p->setOwner($owner);
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    protected function createService(string $name = 'Ménage test', int $duration = 120): CleaningService
    {
        $s = new CleaningService();
        $s->setName($name.' '.(++self::$seq));
        $s->setDuration($duration);
        $this->em->persist($s);
        $this->em->flush();

        return $s;
    }

    protected function createMission(Property $property, ?User $cleaner = null, string $status = CleaningRequest::STATUS_VALIDATED, ?\DateTime $date = null, ?CleaningService $service = null): CleaningRequest
    {
        $m = new CleaningRequest();
        $m->setProperty($property);
        $m->setService($service ?? $this->createService());
        $m->setScheduledDate($date ?? new \DateTime('+2 days'));
        $m->setScheduledTime(new \DateTime('10:00'));
        $m->setStatus($status);
        $m->setAssignedCleaner($cleaner);
        if ($cleaner) {
            $m->setAssignedAt(new \DateTime('-1 day'));
        }
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    protected function createLead(array $o = []): Lead
    {
        $lead = new Lead();
        $lead->setCompanyName($o['company'] ?? 'Société Fictive '.(++self::$seq));
        $lead->setCity($o['city'] ?? 'Montpellier');
        $lead->setEmail($o['email'] ?? 'contact'.self::$seq.'@example.test');
        $lead->setPhone($o['phone'] ?? '0639980001');
        $lead->setStatus($o['status'] ?? 'NEW');
        $lead->setScore($o['score'] ?? 50);
        $lead->setProspectType($o['type'] ?? Lead::TYPE_PROFESSIONAL);
        foreach ($o['setters'] ?? [] as $setter => $value) {
            $lead->$setter($value);
        }
        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }

    protected function createDevis(Lead $lead): Devis
    {
        $d = new Devis();
        $d->setLead($lead);
        $d->setStatus('brouillon');
        $d->setTotal(100.0);
        $d->setCreatedAt(new \DateTimeImmutable());
        $this->em->persist($d);
        $this->em->flush();

        return $d;
    }

    protected function createTarif(float $prix = 50.0): TarifPrestation
    {
        $t = new TarifPrestation();
        $t->setNom('Tarif '.(++self::$seq));
        $t->setCategorie('Test');
        $t->setPrix($prix);
        $t->setUnite('forfait');
        $t->setSurDevis(false);
        $this->em->persist($t);
        $this->em->flush();

        return $t;
    }

    protected function createNotification(User $recipient, string $message = 'Message test'): Notification
    {
        $n = new Notification();
        $n->setRecipient($recipient);
        $n->setType('test');
        $n->setMessage($message);
        $this->em->persist($n);
        $this->em->flush();

        return $n;
    }

    // ---------- Session / CSRF ----------

    protected function login(User $user): void
    {
        $this->client->loginUser($user);
    }

    /** Déconnexion comme un navigateur : POST, jeton, en-tête Origin (jeton « logout » sans état). */
    protected function logout(): void
    {
        $this->client->request('POST', '/logout', ['_csrf_token' => $this->csrf('logout')], [], ['HTTP_ORIGIN' => 'http://localhost']);
    }

    /**
     * Génère un jeton CSRF valide dans la session du client de test.
     */
    protected function csrf(string $tokenId): string
    {
        $container = static::getContainer();
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        $session = $container->get('session.factory')->createSession();
        if ($cookie) {
            $session->setId($cookie->getValue());
        }
        $session->start();
        $request = new Request();
        $request->setSession($session);
        $stack = $container->get('request_stack');
        $stack->push($request);
        try {
            $token = $container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
            $session->save();
        } finally {
            $stack->pop();
        }
        if (!$cookie) {
            $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('MOCKSESSID', $session->getId()));
        }

        return $token;
    }

    protected function reload(object $entity): object
    {
        $this->em->clear();

        return $this->em->find($entity::class, $entity->getId());
    }
}
