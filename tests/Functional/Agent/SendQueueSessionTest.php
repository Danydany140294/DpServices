<?php

namespace App\Tests\Functional\Agent;

use App\Entity\CleaningRequest;
use App\Entity\MissionChecklistItem;
use App\Entity\MissionPhoto;
use App\Entity\User;
use App\EventSubscriber\SessionIdleTimeoutSubscriber;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * LOT 3, correction : la file d'envoi du téléphone ne doit jamais perdre une photo ou une coche.
 * Règles écrites AVANT le code :
 * - session expirée sur une requête JSON : 401 en JSON (jamais une redirection vers /login, que
 *   fetch suivrait et prendrait pour un succès) ; rien n'est enregistré ;
 * - une page normale garde la redirection vers la page de connexion ;
 * - jeton CSRF récent disponible pour l'agent de la mission seulement ; un jeton périmé est signalé
 *   (« csrf ») sans rien enregistrer ; la protection CSRF reste entière ;
 * - le serveur confirme l'élément reçu (identifiant de photo, tâche et état de la coche) ;
 * - refus définitifs marqués « final » ;
 * - durée sans activité : agent 12 h, propriétaire et admin 2 h ; compte désactivé coupé à la
 *   requête suivante (401 en JSON pour la file).
 */
final class SendQueueSessionTest extends AppWebTestCase
{
    private const JSON = ['HTTP_ACCEPT' => 'application/json'];

    /** @return array{0: CleaningRequest, 1: User} */
    private function missionToday(): array
    {
        $service = $this->createService('Ménage file');
        $service->setChecklistTemplate("Cuisine : Sol\nSalle de bain : Douche");
        $this->em->flush();
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'), $service);

        return [$m, $agent];
    }

    private function jpeg(): UploadedFile
    {
        $img = imagecreatetruecolor(800, 600);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 30, 120, 80));
        $path = tempnam(sys_get_temp_dir(), 'dp-file-');
        imagejpeg($img, $path, 85);

        return new UploadedFile($path, 'IMG_0002.JPG', 'image/jpeg', null, true);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'), $content);

        return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }

    private function photoCount(CleaningRequest $m): int
    {
        return $this->em->getRepository(MissionPhoto::class)->count(['mission' => $m->getId()]);
    }

    /** Place la dernière activité de la session du client « il y a $seconds secondes ». */
    private function lastActivityAgo(int $seconds): void
    {
        $container = static::getContainer();
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie, 'session ouverte');
        $session = $container->get('session.factory')->createSession();
        $session->setId($cookie->getValue());
        $session->start();
        $session->set(SessionIdleTimeoutSubscriber::SESSION_KEY, time() - $seconds);
        $session->save();
    }

    public function testExpiredSessionGetsJson401AndNothingIsStored(): void
    {
        [$m] = $this->missionToday();
        // Aucune session (expirée) : la photo arrive quand même avec son jeton d'avant.
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos', ['_token' => 'ancien', 'client_id' => 'ph-expiree-1', 'room' => 'Cuisine'], ['photo' => $this->jpeg()], self::JSON);
        self::assertResponseStatusCodeSame(401);
        $json = $this->json();
        self::assertFalse($json['ok']);
        self::assertTrue($json['login']);
        self::assertStringContainsString('vos photos sont gardées sur ce téléphone', $json['message']);
        self::assertSame(0, $this->photoCount($m));

        $item = $this->em->getRepository(MissionChecklistItem::class)->findOneBy(['mission' => $m->getId()]);
        self::assertNotNull($item);
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/checklist/'.$item->getId(), ['_token' => 'ancien', 'done' => '1'], [], self::JSON);
        self::assertResponseStatusCodeSame(401);
        self::assertFalse($this->reload($item)->isDone());

        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($this->json()['login']);
    }

    /** Trouvé par le test dans le navigateur : après la reconnexion, l'agent arrivait sur la page JSON du jeton. */
    public function testAfterReconnectionTheAgentLandsOnHisSpaceNotOnAQueueAddress(): void
    {
        [$m, $agent] = $this->missionToday();
        $hasher = static::getContainer()->get(\Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface::class);
        $agent->setPassword($hasher->hashPassword($agent, 'mot-de-passe-file-1'));
        $this->em->flush();

        // Session expirée : la file demande un jeton, reçoit 401.
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseStatusCodeSame(401);

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form:not(.logout-form)')->form(), ['_username' => $agent->getEmail(), '_password' => 'mot-de-passe-file-1']);
        self::assertResponseRedirects('/dashboard', null, 'jamais vers /cleaner/mission/…/jeton');
    }

    public function testNormalPagesStillRedirectToLogin(): void
    {
        [$m] = $this->missionToday();
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/photos');
        self::assertResponseRedirects('/login');
    }

    public function testFreshTokenOnlyForTheAssignedAgentAndItWorks(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->json()['final']);

        $this->login($agent);
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $json = $this->json();
        self::assertTrue($json['ok']);
        self::assertSame($m->getId(), $json['mission']);

        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos', ['_token' => $json['token'], 'client_id' => 'ph-jeton-neuf', 'room' => 'Cuisine'], ['photo' => $this->jpeg()], self::JSON);
        self::assertResponseIsSuccessful();
        $rep = $this->json();
        self::assertTrue($rep['ok']);
        self::assertSame('ph-jeton-neuf', $rep['client_id'], 'le serveur confirme la photo reçue');
        self::assertSame(1, $this->photoCount($m));
    }

    public function testStaleCsrfTokenIsFlaggedAndNothingIsStored(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos', ['_token' => 'jeton-d-une-autre-session', 'client_id' => 'ph-csrf-1', 'room' => 'Cuisine'], ['photo' => $this->jpeg()], self::JSON);
        self::assertResponseStatusCodeSame(403);
        $json = $this->json();
        self::assertTrue($json['csrf']);
        self::assertArrayNotHasKey('final', $json, 'un jeton périmé n\'est pas un refus définitif');
        self::assertSame(0, $this->photoCount($m));
    }

    public function testTickIsConfirmedWithTaskAndState(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $item = $this->em->getRepository(MissionChecklistItem::class)->findOneBy(['mission' => $m->getId()]);
        self::assertNotNull($item);
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/checklist/'.$item->getId(), ['_token' => $this->csrf('agent_mission'.$m->getId()), 'done' => '1'], [], self::JSON);
        $json = $this->json();
        self::assertTrue($json['ok']);
        self::assertSame($item->getId(), $json['task']);
        self::assertTrue($json['done']);
    }

    public function testDefinitiveRefusalsAreMarkedFinal(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $faux = tempnam(sys_get_temp_dir(), 'dp-faux-');
        file_put_contents($faux, '<?php echo "pas une image";');
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos', ['_token' => $this->csrf('agent_mission'.$m->getId()), 'client_id' => 'ph-faux-1', 'room' => 'Cuisine'], ['photo' => new UploadedFile($faux, 'photo.jpg', 'image/jpeg', null, true)], self::JSON);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($this->json()['final']);
    }

    public function testAgentStaysConnected12HoursWithoutActivity(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();

        $this->lastActivityAgo(11 * 3600 + 50 * 60);
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseIsSuccessful('11 h 50 sans activité : toujours connecté');

        $this->lastActivityAgo(12 * 3600 + 60);
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($this->json()['login']);

        $this->client->request('GET', '/cleaner');
        self::assertResponseRedirects('/login', null, 'session coupée pour de bon');
    }

    public function testOwnerAndAdminAreDisconnectedAfterTwoHours(): void
    {
        foreach (['ROLE_OWNER' => '/owner', 'ROLE_ADMIN' => '/admin'] as $role => $page) {
            $this->client->getCookieJar()->clear();
            $this->login($this->createUser($role));
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($role);

            $this->lastActivityAgo(3600 + 50 * 60);
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($role.' : 1 h 50, toujours connecté');

            $this->lastActivityAgo(2 * 3600 + 60);
            $this->client->request('GET', $page);
            self::assertResponseRedirects('/login?expiree=1', null, $role.' : 2 h 01, déconnecté');
            $this->client->followRedirect();
            self::assertSelectorExists('[data-session-expiree]');
        }
    }

    public function testDisabledAccountLosesAccessAtTheNextRequest(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        $agent = $this->reload($agent);
        $agent->setActive(false);
        $this->em->flush();

        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/jeton', [], [], self::JSON);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($this->json()['login']);
        $this->client->request('GET', '/cleaner');
        self::assertResponseRedirects('/login');
    }

    public function testAgentPagesExposeOnlyWhatTheQueueNeeds(): void
    {
        [, $agent] = $this->missionToday();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        $body = $crawler->filter('body');
        self::assertSame((string) $agent->getId(), $body->attr('data-agent'));
        self::assertSame('/cleaner/mission/0/jeton', $body->attr('data-jeton-url'));
        self::assertSame('/login', $body->attr('data-connexion-url'));

        $this->login($this->createUser('ROLE_OWNER'));
        $crawler = $this->client->request('GET', '/owner');
        self::assertNull($crawler->filter('body')->attr('data-agent'), 'rien pour les autres espaces');
    }
}
