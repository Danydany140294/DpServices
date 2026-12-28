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
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * SUITE B7 : modèles d'e-mail et de SMS modifiables, avec variables, aperçu réel et compte des caractères.
 * En JSON tant que l'écran « Écrire un message » n'est pas choisi (maquette Q6).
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
    public function liste(): JsonResponse
    {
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
        $erreurs = array_map(static fn ($v) => $v->getMessage(), iterator_to_array($validator->validate($m)));
        $inconnues = array_diff(array_map(static fn ($v) => trim($v, '{} '), ModelesMessages::restes(($m->getObjet() ?? '').' '.$m->getCorps())), array_keys(ModelesMessages::VARIABLES));
        if ([] !== $inconnues) {
            $erreurs[] = 'Variable inconnue : {'.implode('}, {', $inconnues).'}';
        }
        if ([] !== $erreurs) {
            return $this->json(['erreurs' => array_values($erreurs)], 422);
        }
        $nouveau = null === $m->getId();
        $this->em->persist($m);
        $this->em->flush();
        $journal->log($nouveau ? 'Modèle de message créé' : 'Modèle de message modifié', $m->getNom().' ('.$m->getCanal().')');

        return $this->json(self::versTableau($m));
    }

    #[Route('/{id}/supprimer', name: 'app_modeles_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(ModeleMessage $m, Request $request, ActivityLogService $journal): JsonResponse
    {
        $this->denyUnlessCsrf('modeles', $request);
        $nom = $m->getNom();
        $this->em->remove($m);
        $this->em->flush();
        $journal->log('Modèle de message supprimé', $nom);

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

    /** @return array{id: ?int, nom: string, canal: string, objet: ?string, corps: string, modifie_le: string} */
    private static function versTableau(ModeleMessage $m): array
    {
        return ['id' => $m->getId(), 'nom' => $m->getNom(), 'canal' => $m->getCanal(), 'objet' => $m->getObjet(), 'corps' => $m->getCorps(), 'modifie_le' => $m->getUpdatedAt()->format('d/m/Y H:i')];
    }
}
