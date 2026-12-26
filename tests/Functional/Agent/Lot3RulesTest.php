<?php

namespace App\Tests\Functional\Agent;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\MissionChecklistItem;
use App\Entity\MissionPhoto;
use App\Entity\Notification;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * LOT 3 : règles métier écrites AVANT le code.
 * - checklist copiée dans la mission à sa validation ; changer le modèle ensuite ne la modifie pas ;
 * - raison obligatoire (côté serveur) si des tâches ne sont pas cochées ou s'il manque des photos ;
 * - photos : vues par l'admin et l'agent de la mission ; par le propriétaire seulement APRÈS validation de l'admin ;
 * - renvoi d'une photo sans doublon ;
 * - urgent : réservé à l'admin, en tête de la journée de l'agent ;
 * - un autre agent est refusé partout ;
 * - « Tout marquer comme lu » ne touche que ses propres notifications.
 */
final class Lot3RulesTest extends AppWebTestCase
{
    private function serviceWithTemplate(string $template): CleaningService
    {
        $s = $this->createService('Ménage modèle');
        $s->setChecklistTemplate($template);
        $this->em->flush();

        return $s;
    }

    /** @return array{0: CleaningRequest, 1: User, 2: User} mission du jour (validée), son agent, son propriétaire */
    private function missionToday(?CleaningService $service = null, string $name = 'Villa Lot Trois'): array
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($owner, ['name' => $name]), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'), $service);

        return [$m, $agent, $owner];
    }

    /** @return list<MissionChecklistItem> */
    private function items(CleaningRequest $m): array
    {
        return $this->em->getRepository(MissionChecklistItem::class)->findBy(['mission' => $m->getId()], ['position' => 'ASC']);
    }

    private function jpeg(int $w = 1200, int $h = 900): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 40, 140, 90));
        $path = tempnam(sys_get_temp_dir(), 'dp-photo-');
        imagejpeg($img, $path, 85);

        return new UploadedFile($path, 'IMG_0001.JPG', 'image/jpeg', null, true);
    }

    private function upload(CleaningRequest $m, string $clientId, ?UploadedFile $file = null, string $room = 'Cuisine'): void
    {
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos', [
            '_token' => $this->csrf('agent_mission'.$m->getId()),
            'client_id' => $clientId,
            'room' => $room,
        ], ['photo' => $file ?? $this->jpeg()]);
    }

    private function photoCount(CleaningRequest $m): int
    {
        return \count($this->em->getRepository(MissionPhoto::class)->findBy(['mission' => $m->getId()]));
    }

    // ------------------------------------------------------------------ checklist

    public function testChecklistIsCopiedAtValidationFromServiceAndProperty(): void
    {
        $service = $this->serviceWithTemplate("Cuisine : Plan de travail\nCuisine : Sol\nSalle de bain : Douche");
        $owner = $this->createUser('ROLE_OWNER');
        $property = $this->createProperty($owner);
        $property->setChecklistExtra('Terrasse : Balayer');
        $this->em->flush();
        $m = $this->createMission($property, $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_PENDING, new \DateTime('today'), $service);
        self::assertCount(0, $this->items($m), 'rien tant que la demande n\'est pas validée');

        $m->setStatus(CleaningRequest::STATUS_VALIDATED);
        $this->em->flush();

        $labels = array_map(fn (MissionChecklistItem $i) => $i->getRoom().' / '.$i->getLabel(), $this->items($m));
        self::assertSame(['Cuisine / Plan de travail', 'Cuisine / Sol', 'Salle de bain / Douche', 'Terrasse / Balayer'], $labels);
    }

    public function testChangingTheTemplateAfterStartDoesNotChangeTheMission(): void
    {
        $service = $this->serviceWithTemplate("Cuisine : Plan de travail\nCuisine : Sol");
        [$m, $agent] = $this->missionToday($service);
        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$m->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$m->getId())]);

        $service = $this->em->find(CleaningService::class, $service->getId());
        $service->setChecklistTemplate("Chambre : Draps\nChambre : Aspirer\nSéjour : Table");
        $this->em->flush();

        self::assertCount(2, $this->items($m), 'la mission commencée garde ses tâches');
        self::assertSame('Plan de travail', $this->items($m)[0]->getLabel());
    }

    public function testWithoutTemplateTheMissionWorksAsBefore(): void
    {
        [$m, $agent] = $this->missionToday();
        self::assertCount(0, $this->items($m));
        $this->login($agent);
        $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertResponseIsSuccessful();
    }

    public function testAgentTicksOnlyHisMissionAndTheTickIsIdempotent(): void
    {
        [$m, $agent] = $this->missionToday($this->serviceWithTemplate('Cuisine : Sol'));
        $item = $this->items($m)[0];
        $this->login($agent);
        for ($i = 0; $i < 2; ++$i) { // renvoi depuis la file hors ligne : même résultat
            $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/checklist/'.$item->getId(), ['_token' => $this->csrf('agent_mission'.$m->getId()), 'done' => '1']);
            self::assertResponseIsSuccessful();
        }
        self::assertTrue($this->reload($item)->isDone());

        $other = $this->createUser('ROLE_CLEANER');
        $this->login($other);
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/checklist/'.$item->getId(), ['_token' => $this->csrf('agent_mission'.$m->getId()), 'done' => '0']);
        self::assertResponseStatusCodeSame(403);
    }

    // ------------------------------------------------------------- raison obligatoire

    public function testReasonIsRequiredWhenTasksAreNotTicked(): void
    {
        [$m, $agent] = $this->missionToday($this->serviceWithTemplate("Cuisine : Sol\nCuisine : Évier"));
        $this->login($agent);
        foreach (['a', 'b', 'c'] as $id) {
            $this->upload($m, 'photo-'.$id);
        }

        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId())]);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($m)->getStatus(), 'refusé sans raison');

        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId()), 'finish_reason' => 'other', 'finish_note' => '']);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($m)->getStatus(), '« Autre » demande une précision');

        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId()), 'finish_reason' => 'no_product', 'finish_note' => 'Plus de produit sol']);
        $m = $this->reload($m);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $m->getStatus());
        self::assertSame('no_product', $m->getFinishReason());
        self::assertSame('Plus de produit sol', $m->getFinishNote());
    }

    public function testMissingPhotosNeedAReasonButNeverBlockAndAdminIsTold(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->upload($m, 'seule');

        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId())]);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($m)->getStatus());

        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId()), 'finish_reason' => 'no_network']);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->reload($m)->getStatus());
        $notes = $this->em->getRepository(Notification::class)->findBy(['recipient' => $admin]);
        self::assertTrue((bool) array_filter($notes, fn (Notification $n) => str_contains((string) $n->getMessage(), '1 photo sur 3')), 'l\'admin voit qu\'il manque des photos');
    }

    public function testNoReasonNeededWhenAllTasksAndThreePhotos(): void
    {
        [$m, $agent] = $this->missionToday($this->serviceWithTemplate('Cuisine : Sol'));
        $this->login($agent);
        $item = $this->items($m)[0];
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/checklist/'.$item->getId(), ['_token' => $this->csrf('agent_mission'.$m->getId()), 'done' => '1']);
        foreach (['a', 'b', 'c'] as $id) {
            $this->upload($m, 'ok-'.$id);
        }
        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId())]);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->reload($m)->getStatus());
        self::assertNull($this->reload($m)->getFinishReason());
    }

    // ------------------------------------------------------------------- photos

    public function testResendingAPhotoNeverCreatesADuplicate(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->upload($m, 'meme-photo-123');
        self::assertResponseIsSuccessful();
        $this->upload($m, 'meme-photo-123');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->photoCount($m));
    }

    public function testPhotoIsReencodedWithoutMetadataAndResized(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->upload($m, 'grande', $this->jpeg(3000, 2000));
        $photo = $this->em->getRepository(MissionPhoto::class)->findOneBy(['mission' => $m->getId()]);
        self::assertNotNull($photo);
        $this->client->request('GET', '/missions/photos/'.$photo->getId());
        self::assertResponseIsSuccessful();
        $bytes = (string) $this->client->getInternalResponse()->getContent();
        $size = getimagesizefromstring($bytes);
        self::assertSame(1600, $size[0], 'côté long ramené à 1600 px');
        self::assertStringNotContainsString('Exif', substr($bytes, 0, 200), 'aucune métadonnée');
        $cc = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cc);
        self::assertStringContainsString('private', $cc);
    }

    public function testFakeImageIsRefused(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $path = tempnam(sys_get_temp_dir(), 'dp-faux-');
        file_put_contents($path, '<?php echo "pas une image";');
        $this->upload($m, 'faux', new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->photoCount($m));
    }

    public function testPhotosAreSeenByTheRightRoleOnly(): void
    {
        [$m, $agent, $owner] = $this->missionToday();
        $this->login($agent);
        $this->upload($m, 'visible');
        $photo = $this->em->getRepository(MissionPhoto::class)->findOneBy(['mission' => $m->getId()]);
        $url = '/missions/photos/'.$photo->getId();

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        $this->login($owner);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'pas avant la validation de l\'admin');

        $m = $this->reload($m);
        $m->setStatus(CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->em->flush();
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'fin envoyée mais pas validée : toujours non');

        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $m = $this->reload($m);
        $m->setStatus(CleaningRequest::STATUS_COMPLETED);
        $this->em->flush();
        $this->login($owner);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403, 'un autre propriétaire : jamais');
    }

    public function testAgentDeletesAPhotoOnlyBeforeTheEndIsSent(): void
    {
        [$m, $agent] = $this->missionToday();
        $this->login($agent);
        $this->upload($m, 'a-supprimer');
        $this->upload($m, 'a-garder');
        $photos = $this->em->getRepository(MissionPhoto::class)->findBy(['mission' => $m->getId()], ['id' => 'ASC']);

        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos/'.$photos[0]->getId().'/delete', ['_token' => $this->csrf('agent_mission'.$m->getId())]);
        self::assertSame(1, $this->photoCount($m));

        $m = $this->reload($m);
        $m->setStatus(CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->em->flush();
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/photos/'.$photos[1]->getId().'/delete', ['_token' => $this->csrf('agent_mission'.$m->getId())]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->photoCount($m));
    }

    public function testAnotherAgentCannotUploadNorSeeTheSheet(): void
    {
        [$m] = $this->missionToday();
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->upload($m, 'intrus');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->photoCount($m));
        $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/terminer');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAgentCannotActBeforeThePlannedDay(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->login($agent);
        $this->upload($m, 'trop-tot');
        self::assertResponseStatusCodeSame(403);
    }

    // ------------------------------------------------------------------- urgent

    public function testUrgentIsAdminOnlyAndComesFirstForTheAgent(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $early = $this->createMission($this->createProperty($owner, ['name' => 'Studio Tôt']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $urgent = $this->createMission($this->createProperty($owner, ['name' => 'Villa Urgente']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $urgent->setScheduledTime(new \DateTime('16:00'));
        $this->em->flush();

        // L'admin coche « Urgent » dans le formulaire de la mission.
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests/'.$urgent->getId().'/validate');
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[urgent]']->tick();
        $this->client->submit($form);
        self::assertTrue($this->reload($urgent)->isUrgent());

        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        $ordre = $crawler->filter('[data-mission-id]')->each(fn ($n) => (int) $n->attr('data-mission-id'));
        self::assertSame($urgent->getId(), $ordre[0], 'l\'urgente passe en tête de la journée');
        self::assertStringContainsString('Urgent', $crawler->filter('[data-mission-id="'.$urgent->getId().'"]')->first()->text());
        self::assertNotSame($early->getId(), $ordre[0]);

        // Le propriétaire ne peut pas marquer une demande urgente (pas de champ dans son formulaire).
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/requests/new');
        self::assertCount(0, $crawler->filter('[name$="[urgent]"]'));
    }

    // ------------------------------------------------------- tout marquer comme lu

    public function testMarkAllReadOnlyTouchesOwnNotifications(): void
    {
        foreach (['ROLE_CLEANER', 'ROLE_OWNER', 'ROLE_ADMIN'] as $role) {
            $me = $this->createUser($role);
            $other = $this->createUser($role);
            $mine = [$this->createNotification($me), $this->createNotification($me)];
            $theirs = $this->createNotification($other);
            $this->login($me);
            $this->client->request('POST', '/notifications/read-all', ['_token' => $this->csrf('notifications_read_all')]);
            self::assertResponseRedirects();
            foreach ($mine as $n) {
                self::assertTrue($this->reload($n)->isRead(), $role);
            }
            self::assertFalse($this->reload($theirs)->isRead(), $role.' : jamais les notifications des autres');
        }
    }
}
