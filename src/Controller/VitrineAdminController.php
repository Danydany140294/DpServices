<?php

namespace App\Controller;

use App\Service\ActivityLogService;
use App\Service\Site\SitePhotoLibrary;
use App\Service\Site\VitrineProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * LOT 8 : Paramètres → Vitrine. Textes, prestations, prix, zone, horaires, mentions légales, paire avant / après,
 * et la case « Publier la vitrine » (décochée par défaut). Publier est refusé tant qu'une mention obligatoire manque.
 */
#[IsGranted('ROLE_ADMIN')]
class VitrineAdminController extends AbstractController
{
    use CsrfGuardTrait;

    private const PHOTO_MAX_OCTETS = 10 * 1024 * 1024;

    #[Route('/admin/vitrine', name: 'app_vitrine_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, VitrineProvider $provider, SitePhotoLibrary $photos, ActivityLogService $journal): Response
    {
        $v = $provider->get();
        $statut = 200;
        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('vitrine_edit', $request);
            $r = $request->request;
            $avant = $v->isPubliee();
            $v->setTitre($r->getString('titre'))->setAccroche($r->getString('accroche'))
                ->setZoneCodesPostaux($r->getString('zone_codes'))->setZoneTexte($r->getString('zone_texte'))
                ->setHoraires($r->getString('horaires'))->setDelaiReponse($r->getString('delai'))
                ->setEditeur($r->getString('editeur'))->setFormeCapital($r->getString('forme_capital'))->setRcs($r->getString('rcs'))
                ->setDirecteurPublication($r->getString('directeur'))
                ->setHebergeurNom($r->getString('hebergeur_nom'))->setHebergeurAdresse($r->getString('hebergeur_adresse'))
                ->setHebergeurTelephone($r->getString('hebergeur_telephone'))->setPaireLegende($r->getString('paire_legende'));
            // all() renvoie toujours un tableau (et refuse une valeur qui n'en est pas un).
            $v->setPrestations($r->all('prestations'));
            $v->setPourquoi($r->all('pourquoi'));

            $veutPublier = '1' === $r->get('publiee');
            $manquantes = $provider->mentionsManquantes($v);
            if ($veutPublier && [] !== $manquantes) {
                $v->setPubliee(false);
                $provider->save($v);
                $this->addFlash('error', 'Réglages enregistrés, mais la vitrine n’est pas publiée : il manque '.implode(', ', $manquantes).'.');
                $statut = 422;
            } else {
                $v->setPubliee($veutPublier);
                $provider->save($v);
                if ($avant !== $veutPublier) {
                    $journal->log($veutPublier ? 'Vitrine publiée' : 'Vitrine retirée', $veutPublier ? 'La vitrine est visible des visiteurs.' : 'Les visiteurs voient de nouveau la page de connexion.');
                }
                $this->addFlash('success', $veutPublier ? 'Réglages enregistrés. La vitrine est publiée.' : 'Réglages enregistrés. La vitrine n’est pas publiée : seul l’aperçu la montre.');

                return $this->redirectToRoute('app_vitrine_edit');
            }
        }

        return $this->render('vitrine/edit.html.twig', [
            'v' => $v,
            'entreprise' => $provider->entreprise(),
            'manquantes' => $provider->mentionsManquantes($v),
            'paire' => ['avant' => $photos->paire($v->getPaireAvant()), 'apres' => $photos->paire($v->getPaireApres())],
            'max' => \App\Entity\Vitrine::MAX_PRESTATIONS,
            'max_pourquoi' => \App\Entity\Vitrine::MAX_POURQUOI,
            'pourquoi_max_car' => \App\Entity\Vitrine::POURQUOI_MAX_CAR,
            'pourquoi_proposes' => \App\Entity\Vitrine::POURQUOI_PROPOSES,
        ], new Response(null, $statut));
    }

    /** Paire avant / après : deux photos ensemble, avec l'accord du propriétaire du logement (page publique). */
    #[Route('/admin/vitrine/paire', name: 'app_vitrine_pair_add', methods: ['POST'])]
    public function addPair(Request $request, VitrineProvider $provider, SitePhotoLibrary $photos, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('vitrine_paire', $request);
        $avant = $request->files->get('avant');
        $apres = $request->files->get('apres');
        $retour = $this->redirectToRoute('app_vitrine_edit', ['_fragment' => 'avant-apres']);
        if (!$avant instanceof UploadedFile || !$avant->isValid() || !$apres instanceof UploadedFile || !$apres->isValid()) {
            $this->addFlash('error', 'Choisissez les deux photos : avant et après.');

            return $retour;
        }
        if ('1' !== $request->request->get('accord')) {
            $this->addFlash('error', 'Cochez la case : les photos doivent avoir l’accord du propriétaire du logement, sans personne ni document visible.');

            return $retour;
        }
        if ($avant->getSize() > self::PHOTO_MAX_OCTETS || $apres->getSize() > self::PHOTO_MAX_OCTETS) {
            $this->addFlash('error', 'Photo trop lourde (10 Mo au maximum).');

            return $retour;
        }
        try {
            $nomAvant = $photos->storePaire($avant);
            try {
                $nomApres = $photos->storePaire($apres);
            } catch (\InvalidArgumentException $e) {
                $photos->removePaire($nomAvant);
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());

            return $retour;
        }
        $v = $provider->get();
        $photos->removePaire($v->getPaireAvant());
        $photos->removePaire($v->getPaireApres());
        $v->setPaire($nomAvant, $nomApres);
        $provider->save($v);
        $journal->log('Vitrine : paire avant / après ajoutée', 'Avec l’accord déclaré du propriétaire du logement.');
        $this->addFlash('success', 'Paire ajoutée. Les photos sont allégées et leurs informations cachées (lieu, appareil, date) retirées.');

        return $retour;
    }

    #[Route('/admin/vitrine/paire/retirer', name: 'app_vitrine_pair_remove', methods: ['POST'])]
    public function removePair(Request $request, VitrineProvider $provider, SitePhotoLibrary $photos, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('vitrine_paire_retirer', $request);
        $v = $provider->get();
        $photos->removePaire($v->getPaireAvant());
        $photos->removePaire($v->getPaireApres());
        $v->setPaire(null, null);
        $provider->save($v);
        $journal->log('Vitrine : paire avant / après retirée');
        $this->addFlash('success', 'Paire retirée : la section « Avant / après » n’apparaît plus.');

        return $this->redirectToRoute('app_vitrine_edit', ['_fragment' => 'avant-apres']);
    }
}
