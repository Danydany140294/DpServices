<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Entity\ModeleMessage;
use App\Service\Acquisition\ModelesMessages;
use App\Service\ActivityLogService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * SUITE B7 : modèles d'e-mail et de SMS modifiables, avec variables, aperçu réel et compte des caractères.
 * Page « Modèles de messages » (28/12/2026, avec les composants des écrans Q1 à Q7) : liste, création, modification,
 * suppression confirmée. Les appels en arrière-plan (« Écrire un message ») gardent leurs réponses JSON.
 */
#[Route('/acquisition/modeles')]
#[IsGranted('ROLE_ADMIN')]
class ModeleMessageController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('', name: 'app_modeles', methods: ['GET'])]
    public function liste(Request $request): Response
    {
        if (!self::veutJson($request)) {
            try {
                $modeles = $this->em->getRepository(ModeleMessage::class)->findBy([], ['canal' => 'ASC', 'nom' => 'ASC']);
                $erreur = false;
            } catch (\Throwable) {
                $modeles = [];
                $erreur = true;
            }

            return $this->render('modele_message/index.html.twig', ['modeles' => $modeles, 'erreur' => $erreur]);
        }

        return $this->json([
            'modeles' => array_map(self::versTableau(...), $this->em->getRepository(ModeleMessage::class)->findBy([], ['nom' => 'ASC'])),
            'variables' => ModelesMessages::VARIABLES,
            'csrf' => $this->container->get('security.csrf.token_manager')->getToken('modeles')->getValue(),
        ]);
    }

    /** Crée (sans id) ou modifie (avec id) un modèle. */
    #[Route('', name: 'app_modeles_enregistrer', methods: ['POST'])]
    public function enregistrer(Request $request, ValidatorInterface $validator, ActivityLogService $journal): JsonResponse
    {
        $this->denyUnlessCsrf('modeles', $request);
        $d = json_decode($request->getContent(), true);
        if (!is_array($d)) {
            return $this->json(['erreurs' => ['Données illisibles.']], 400);
        }
        $m = isset($d['id']) ? $this->em->find(ModeleMessage::class, (int) $d['id']) : new ModeleMessage();
        if (!$m instanceof ModeleMessage) {
            throw $this->createNotFoundException('Modèle introuvable.');
        }
        $m->setNom((string) ($d['nom'] ?? ''))->setCanal((string) ($d['canal'] ?? ModeleMessage::EMAIL))
            ->setObjet(isset($d['objet']) ? (string) $d['objet'] : null)->setCorps((string) ($d['corps'] ?? ''))->touch();
        $erreurs = self::erreurs($m, $validator);
        if ([] !== $erreurs) {
            return $this->json(['erreurs' => $erreurs], 422);
        }
        $nouveau = null === $m->getId();
        $this->em->persist($m);
        $this->em->flush();
        $journal->log($nouveau ? 'Modèle de message créé' : 'Modèle de message modifié', $m->getNom().' ('.$m->getCanal().')');

        return $this->json(self::versTableau($m));
    }

    /** Page de création (formulaire classique, sans script obligatoire). */
    #[Route('/nouveau', name: 'app_modeles_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(Request $request, ValidatorInterface $validator, ActivityLogService $journal, ModelesMessages $modeles): Response
    {
        $m = (new ModeleMessage())->setCanal(ModeleMessage::SMS === $request->query->get('canal') ? ModeleMessage::SMS : ModeleMessage::EMAIL);

        return $this->formulaire($m, $request, $validator, $journal, $modeles);
    }

    #[Route('/{id}/modifier', name: 'app_modeles_modifier', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function modifier(ModeleMessage $m, Request $request, ValidatorInterface $validator, ActivityLogService $journal, ModelesMessages $modeles): Response
    {
        return $this->formulaire($m, $request, $validator, $journal, $modeles);
    }

    #[Route('/{id}/supprimer', name: 'app_modeles_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(ModeleMessage $m, Request $request, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('modeles', $request);
        $nom = $m->getNom();
        $this->em->remove($m);
        $this->em->flush();
        $journal->log('Modèle de message supprimé', $nom);
        if (!$request->headers->has('X-CSRF-Token') && !self::veutJson($request)) {
            $this->addFlash('success', 'Modèle « '.$nom.' » supprimé.');

            return $this->redirectToRoute('app_modeles');
        }

        return $this->json(['supprime' => $nom]);
    }

    /** Aperçu réel du modèle pour un prospect : texte rempli, variables vides, caractères, nombre de SMS, alertes. */
    #[Route('/{id}/apercu/{lead}', name: 'app_modeles_apercu', requirements: ['id' => '\d+', 'lead' => '\d+'], methods: ['GET'])]
    public function apercu(ModeleMessage $m, int $lead, ModelesMessages $modeles): JsonResponse
    {
        $prospect = $this->em->find(Lead::class, $lead) ?? throw $this->createNotFoundException('Prospect introuvable.');
        $r = $modeles->rendre(ModeleMessage::EMAIL === $m->getCanal() ? $m->getObjet() : null, $m->getCorps(), $prospect);

        return $this->json($r + ['envoi_possible' => [] === $r['manquantes'] && [] === $r['inconnues']]);
    }

    private function formulaire(ModeleMessage $m, Request $request, ValidatorInterface $validator, ActivityLogService $journal, ModelesMessages $modeles): Response
    {
        $erreurs = [];
        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('modeles', $request);
            $canal = ModeleMessage::SMS === $request->request->get('canal') ? ModeleMessage::SMS : ModeleMessage::EMAIL;
            $m->setNom((string) $request->request->get('nom', ''))->setCanal($canal)
                ->setObjet(ModeleMessage::EMAIL === $canal ? (string) $request->request->get('objet', '') : null)
                ->setCorps((string) $request->request->get('corps', ''))->touch();
            $erreurs = self::erreurs($m, $validator);
            if ([] === $erreurs) {
                $nouveau = null === $m->getId();
                $this->em->persist($m);
                $this->em->flush();
                $journal->log($nouveau ? 'Modèle de message créé' : 'Modèle de message modifié', $m->getNom().' ('.$m->getCanal().')');
                $this->addFlash('success', 'Modèle « '.$m->getNom().' » enregistré.');

                return $this->redirectToRoute('app_modeles');
            }
            $this->em->detach($m);
        }

        // Aperçu réel : sur un des prospects les plus récents (au choix), sinon sur une fiche vide (variables du prospect vides).
        $prospects = $this->em->getRepository(Lead::class)->findBy([], ['id' => 'DESC'], 20);
        $valeurs = [];
        foreach ($prospects as $p) {
            $valeurs[(string) $p->getId()] = $modeles->valeursPour($p);
        }
        $exemple = $prospects[0] ?? new Lead();
        $apercu = $modeles->rendre(ModeleMessage::EMAIL === $m->getCanal() ? $m->getObjet() : null, $m->getCorps(), $exemple);

        return $this->render('modele_message/formulaire.html.twig', [
            'modele' => $m, 'erreurs' => $erreurs, 'prospects' => $prospects, 'valeurs' => $valeurs ?: ['0' => $modeles->valeursPour($exemple)],
            'apercu' => $apercu, 'variables' => ModelesMessages::VARIABLES,
        ], new Response(null, [] === $erreurs ? 200 : 422));
    }

    /** @return list<string> */
    private static function erreurs(ModeleMessage $m, ValidatorInterface $validator): array
    {
        $erreurs = array_map(static fn ($v) => (string) $v->getMessage(), iterator_to_array($validator->validate($m)));
        $inconnues = array_diff(array_map(static fn ($v) => trim($v, '{} '), ModelesMessages::restes(($m->getObjet() ?? '').' '.$m->getCorps())), array_keys(ModelesMessages::VARIABLES));
        if ([] !== $inconnues) {
            $erreurs[] = 'Variable inconnue : {'.implode('}, {', $inconnues).'}';
        }

        return array_values($erreurs);
    }

    /** Appel en arrière-plan (fetch) ou ?format=json : réponse JSON ; navigation normale : la page. */
    private static function veutJson(Request $request): bool
    {
        return 'json' === $request->query->get('format') || 'json' === $request->getPreferredFormat('html') || $request->isXmlHttpRequest();
    }

    /** @return array{id: ?int, nom: string, canal: string, objet: ?string, corps: string, modifie_le: string} */
    private static function versTableau(ModeleMessage $m): array
    {
        return ['id' => $m->getId(), 'nom' => $m->getNom(), 'canal' => $m->getCanal(), 'objet' => $m->getObjet(), 'corps' => $m->getCorps(), 'modifie_le' => $m->getUpdatedAt()->format('d/m/Y H:i')];
    }
}
