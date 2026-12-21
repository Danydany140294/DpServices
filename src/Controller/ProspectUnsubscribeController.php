<?php

namespace App\Controller;

use App\Entity\ProspectionSend;
use App\Repository\ProspectionSendRepository;
use App\Service\Prospection\OppositionService;
use App\Service\Prospection\UnsubscribeSigner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Désinscription de la prospection par lien signé (décision 5).
 *
 * GET : page de confirmation (un simple aperçu de lien par un antivirus ne
 * désinscrit pas). POST : inscription sur la liste d'opposition ; la signature
 * du lien tient lieu de preuve, ce qui permet aussi la désinscription « en un
 * clic » des logiciels de messagerie (RFC 8058).
 */
class ProspectUnsubscribeController extends AbstractController
{
    #[Route('/stop/{id}/{sig}', name: 'app_prospect_unsubscribe', requirements: ['id' => '\d+', 'sig' => '[a-f0-9]{16}'], methods: ['GET', 'POST'])]
    public function unsubscribe(int $id, string $sig, Request $request, UnsubscribeSigner $signer, ProspectionSendRepository $sends, OppositionService $opposition): Response
    {
        $send = $signer->check($id, $sig) ? $sends->find($id) : null;
        if (!$send instanceof ProspectionSend) {
            return $this->noIndex($this->render('prospection/unsubscribe.html.twig', ['state' => 'invalid'], new Response('', Response::HTTP_NOT_FOUND)));
        }

        if ($request->isMethod('POST')) {
            if (null !== ($lead = $send->getLead())) {
                $opposition->opposeLead($lead, 'lien de désinscription');
            }
            // Empreintes mémorisées à l'envoi : valables même si le prospect a été supprimé depuis.
            $opposition->opposeHashes($send->getEmailHash(), $send->getPhoneHash(), 'lien de désinscription');

            return $this->noIndex($this->render('prospection/unsubscribe.html.twig', ['state' => 'done']));
        }

        return $this->noIndex($this->render('prospection/unsubscribe.html.twig', ['state' => 'confirm']));
    }

    private function noIndex(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
