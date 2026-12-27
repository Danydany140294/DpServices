<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\MissionChecklistItem;
use App\Entity\MissionPhoto;
use App\Repository\MissionChecklistItemRepository;
use App\Repository\MissionPhotoRepository;
use App\Security\MissionVoter;
use App\Service\Mission\FinishCheck;
use App\Service\Mission\MissionPhotoPolicy;
use App\Service\Mission\MissionPhotoStorage;
use App\Service\Mission\MissionWorkflow;
use App\Service\Time\LocalTime;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * LOT 3 : fiche, checklist, photos de fin et « Terminer » pour l'agent.
 * L'agent n'agit que sur SES missions (MissionVoter::COMPLETE), et seulement quand la mission
 * peut être terminée (MissionWorkflow::AGENT_COMPLETE : validée, le jour prévu ou après, à l'heure
 * du logement). Chaque envoi porte un jeton CSRF propre à la mission.
 * Les réponses JSON servent la file d'envoi du téléphone (assets/js/agent.js) : chaque requête est
 * rejouable sans effet en double (coche = état fixé, photo = identifiant du téléphone).
 */
class AgentMissionController extends AbstractController
{
    use AppUserTrait;

    public const MAX_PHOTOS = 30;

    public function __construct(
        private readonly MissionWorkflow $workflow,
        private readonly FinishCheck $finish,
        private readonly MissionChecklistItemRepository $items,
        private readonly MissionPhotoRepository $photos,
        private readonly EntityManagerInterface $em,
        private readonly LocalTime $time,
    ) {
    }

    // ------------------------------------------------------------------ pages

    /** Fiche mission en 4 étapes : y aller, entrer, consignes et matériel, ménage. */
    #[Route('/cleaner/mission/{id}', name: 'app_cleaner_mission', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_CLEANER')]
    public function sheet(CleaningRequest $mission): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);
        $state = $this->finish->evaluate($mission);
        // Étape ouverte d'office selon l'avancement.
        $step = match (true) {
            CleaningRequest::STATUS_VALIDATED !== $mission->getStatus() => 4,
            null !== $mission->getStartedAt() => 4,
            default => 1,
        };

        return $this->noStore($this->render('cleaner/mission.html.twig', [
            'mission' => $mission,
            'state' => $state,
            'step' => $step,
            'canAct' => $this->workflow->can(MissionWorkflow::AGENT_COMPLETE, $mission, $this->appUser()),
        ]));
    }

    #[Route('/cleaner/mission/{id}/checklist', name: 'app_cleaner_checklist', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_CLEANER')]
    public function checklist(CleaningRequest $mission): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);
        $state = $this->finish->evaluate($mission);
        if (0 === $state['total']) {
            return $this->redirectToRoute('app_cleaner_photos', ['id' => $mission->getId()]);
        }

        return $this->noStore($this->render('cleaner/checklist.html.twig', [
            'mission' => $mission,
            'state' => $state,
            'rooms' => self::byRoom($state['items']),
            'canAct' => $this->workflow->can(MissionWorkflow::AGENT_COMPLETE, $mission, $this->appUser()),
        ]));
    }

    #[Route('/cleaner/mission/{id}/photos', name: 'app_cleaner_photos', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_CLEANER')]
    public function photosPage(CleaningRequest $mission): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);
        $state = $this->finish->evaluate($mission);
        $rooms = array_keys(self::byRoom($state['items']));

        return $this->noStore($this->render('cleaner/photos.html.twig', [
            'mission' => $mission,
            'state' => $state,
            'rooms' => $rooms,
            'photos' => $this->photos->forMission($mission),
            'canAct' => $this->workflow->can(MissionWorkflow::AGENT_COMPLETE, $mission, $this->appUser()),
            'maxPhotos' => self::MAX_PHOTOS,
        ]));
    }

    #[Route('/cleaner/mission/{id}/terminer', name: 'app_cleaner_finish', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_CLEANER')]
    public function finishPage(CleaningRequest $mission): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);

        return $this->noStore($this->render('cleaner/terminer.html.twig', [
            'mission' => $mission,
            'state' => $this->finish->evaluate($mission),
            'reasons' => FinishCheck::REASONS,
            'canAct' => $this->workflow->can(MissionWorkflow::AGENT_COMPLETE, $mission, $this->appUser()),
        ]));
    }

    // ---------------------------------------------------------------- actions

    /**
     * Jeton CSRF récent pour la file d'envoi : le jeton gardé sur le téléphone devient invalide
     * après une reconnexion (nouvelle session). La protection CSRF reste entière : ce jeton n'est
     * lisible que par l'agent connecté de la mission, sur le site lui-même.
     */
    #[Route('/cleaner/mission/{id}/jeton', name: 'app_cleaner_mission_token', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_CLEANER')]
    public function token(CleaningRequest $mission, CsrfTokenManagerInterface $csrf): Response
    {
        if (!$this->isGranted(MissionVoter::COMPLETE, $mission)) {
            return $this->json(['ok' => false, 'final' => true, 'message' => 'Cette mission n\'est pas la vôtre.'], 403);
        }

        return $this->noStore($this->json(['ok' => true, 'mission' => $mission->getId(), 'token' => $csrf->getToken('agent_mission'.$mission->getId())->getValue()]));
    }

    /** Coche ou décoche une tâche. État fixé (done=1 ou 0), jamais une bascule. */
    #[Route('/cleaner/mission/{id}/checklist/{item}', name: 'app_cleaner_checklist_tick', requirements: ['id' => '\d+', 'item' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_CLEANER')]
    public function tick(CleaningRequest $mission, int $item, Request $request): Response
    {
        if (null !== ($refus = $this->guard($mission, $request))) {
            return $refus;
        }
        $task = $this->items->find($item);
        if (!$task instanceof MissionChecklistItem || $task->getMission()->getId() !== $mission->getId()) {
            return $this->json(['ok' => false, 'final' => true, 'message' => 'Tâche introuvable.'], 404);
        }
        $task->setDone('1' === (string) $request->request->get('done'), $this->time->now());
        $this->em->flush();
        $state = $this->finish->evaluate($mission);

        return $this->json(['ok' => true, 'task' => $task->getId(), 'done' => $task->isDone(), 'total' => $state['total'], 'checked' => $state['done']]);
    }

    /**
     * Partie 1 b : commentaire court sur une tâche. Texte fixé (vide = effacé), jamais ajouté : un renvoi
     * depuis la file hors ligne donne le même résultat. Mêmes garde-fous que la coche (agent de la mission,
     * jeton, jusqu'à l'envoi de la fin). Ne coche ni ne décoche jamais la tâche.
     */
    #[Route('/cleaner/mission/{id}/checklist/{item}/commentaire', name: 'app_cleaner_checklist_comment', requirements: ['id' => '\d+', 'item' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_CLEANER')]
    public function comment(CleaningRequest $mission, int $item, Request $request): Response
    {
        if (null !== ($refus = $this->guard($mission, $request))) {
            return $refus;
        }
        $task = $this->items->find($item);
        if (!$task instanceof MissionChecklistItem || $task->getMission()->getId() !== $mission->getId()) {
            return $this->json(['ok' => false, 'final' => true, 'message' => 'Tâche introuvable.'], 404);
        }
        $texte = (string) $request->request->get('comment', '');
        if (mb_strlen(trim($texte)) > MissionChecklistItem::COMMENT_MAX) {
            return $this->json(['ok' => false, 'final' => true, 'message' => sprintf('Commentaire trop long (%d caractères au plus).', MissionChecklistItem::COMMENT_MAX)], 422);
        }
        $task->setComment($texte, $this->time->now());
        $this->em->flush();

        return $this->json(['ok' => true, 'task' => $task->getId(), 'comment' => $task->getComment() ?? '']);
    }

    #[Route('/cleaner/mission/{id}/photos', name: 'app_cleaner_photo_upload', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_CLEANER')]
    public function upload(CleaningRequest $mission, Request $request, MissionPhotoStorage $storage): Response
    {
        if (null !== ($refus = $this->guard($mission, $request))) {
            return $refus;
        }
        $clientId = (string) $request->request->get('client_id', '');
        if (1 !== preg_match('/^[A-Za-z0-9_-]{4,64}$/', $clientId)) {
            return $this->json(['ok' => false, 'final' => true, 'message' => 'Identifiant de photo invalide.'], 422);
        }
        // Renvoi d'une photo déjà reçue : on répond comme la première fois, sans doublon.
        if (null !== ($existing = $this->photos->findByClientId($mission, $clientId))) {
            return $this->json($this->photoJson($existing, $mission));
        }
        if ($this->photos->countFor($mission) >= self::MAX_PHOTOS) {
            return $this->json(['ok' => false, 'final' => true, 'message' => sprintf('%d photos au plus par mission.', self::MAX_PHOTOS)], 422);
        }
        $file = $request->files->get('photo');
        if (!$file instanceof UploadedFile) {
            return $this->json(['ok' => false, 'final' => true, 'message' => 'Photo non reçue (trop lourde ?) : 12 Mo au plus.'], 422);
        }
        try {
            $stored = $storage->store($file);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['ok' => false, 'final' => true, 'message' => $e->getMessage()], 422);
        }
        $photo = new MissionPhoto($mission, $this->appUser(), (string) $request->request->get('room', ''), $stored['filename'], $clientId, $stored['width'], $stored['height'], $stored['size'], $this->time->now());
        $this->em->persist($photo);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Deux envois simultanés de la même photo : on garde la première.
            $storage->delete($stored['filename']);
            $this->em->clear();
            $existing = $this->photos->findOneBy(['mission' => $mission->getId(), 'clientId' => $clientId]);

            return $existing ? $this->json($this->photoJson($existing, $mission)) : $this->json(['ok' => false, 'message' => 'Réessayez.'], 409);
        }

        return $this->json($this->photoJson($photo, $mission));
    }

    #[Route('/cleaner/mission/{id}/photos/{photo}/delete', name: 'app_cleaner_photo_delete', requirements: ['id' => '\d+', 'photo' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_CLEANER')]
    public function delete(CleaningRequest $mission, int $photo, Request $request, MissionPhotoStorage $storage): Response
    {
        if (null !== ($refus = $this->guard($mission, $request))) {
            return $refus;
        }
        $p = $this->photos->find($photo);
        if ($p instanceof MissionPhoto && $p->getMission()->getId() === $mission->getId()) {
            $storage->delete($p->getFilename());
            $this->em->remove($p);
            $this->em->flush();
        }

        return $this->json(['ok' => true, 'deleted' => $photo, 'photos' => $this->photos->countFor($mission)]);
    }

    /** Photo servie après contrôle (MissionPhotoPolicy). Jamais d'adresse publique, jamais en cache. */
    #[Route('/missions/photos/{id}', name: 'app_mission_photo', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function show(MissionPhoto $photo, MissionPhotoPolicy $policy, MissionPhotoStorage $storage): Response
    {
        $user = $this->getUser();
        if (!$policy->canView($user instanceof \App\Entity\User ? $user : null, $photo->getMission())) {
            throw $this->createAccessDeniedException();
        }
        $path = $storage->path($photo->getFilename());
        if (null === $path) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'photo-'.$photo->getId().'.jpg');
        $response->headers->set('Content-Type', 'image/jpeg');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    // ----------------------------------------------------------------- outils

    /**
     * Refus clair (JSON) : pas sa mission, pas le bon jour, fin déjà envoyée, ou jeton invalide.
     * « final » = refus définitif (le téléphone garde la photo visible avec la raison) ;
     * « csrf » = jeton périmé (le téléphone demande un jeton récent et réessaie, sans rien effacer).
     */
    private function guard(CleaningRequest $mission, Request $request): ?JsonResponse
    {
        if (!$this->isGranted(MissionVoter::COMPLETE, $mission)) {
            return $this->json(['ok' => false, 'final' => true, 'message' => 'Cette mission n\'est pas la vôtre.'], 403);
        }
        if (!$this->isCsrfTokenValid('agent_mission'.$mission->getId(), (string) $request->request->get('_token'))) {
            return $this->json(['ok' => false, 'message' => 'Jeton de sécurité expiré.', 'csrf' => true], 403);
        }
        if (!$this->workflow->can(MissionWorkflow::AGENT_COMPLETE, $mission, $this->appUser())) {
            return $this->json(['ok' => false, 'message' => 'Cette mission ne peut plus être modifiée (pas encore le jour prévu, ou fin déjà envoyée).', 'final' => true], 403);
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function photoJson(MissionPhoto $p, CleaningRequest $m): array
    {
        return [
            'ok' => true,
            'id' => $p->getId(),
            'client_id' => $p->getClientId(),
            'room' => $p->getRoom(),
            'url' => $this->generateUrl('app_mission_photo', ['id' => $p->getId()]),
            'delete_url' => $this->generateUrl('app_cleaner_photo_delete', ['id' => $m->getId(), 'photo' => $p->getId()]),
            'photos' => $this->photos->countFor($m),
        ];
    }

    /**
     * @param list<MissionChecklistItem> $items
     *
     * @return array<string, list<MissionChecklistItem>>
     */
    public static function byRoom(array $items): array
    {
        $rooms = [];
        foreach ($items as $i) {
            $rooms[$i->getRoom()][] = $i;
        }

        return $rooms;
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
