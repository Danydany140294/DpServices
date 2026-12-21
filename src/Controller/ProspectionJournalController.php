<?php

namespace App\Controller;

use App\Entity\ProspectionSend;
use App\Repository\ProspectionSendRepository;
use App\Repository\ProspectOppositionRepository;
use App\Service\Prospection\ProspectionSender;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Traçabilité de la prospection (décision 5) : chaque tentative, son résultat
 * et la raison d'un blocage ; plafonds restants ; taille de la liste d'opposition.
 */
#[IsGranted('ROLE_ADMIN')]
class ProspectionJournalController extends AbstractController
{
    #[Route('/acquisition/prospection/journal', name: 'app_prospection_journal', methods: ['GET'])]
    public function index(ProspectionSendRepository $sends, ProspectOppositionRepository $oppositions, ProspectionSender $sender): Response
    {
        return $this->render('prospection/journal.html.twig', [
            'sends' => $sends->findRecent(200),
            'oppositionCount' => $oppositions->count([]),
            'remainingEmails' => $sender->remainingToday(ProspectionSend::CHANNEL_EMAIL),
            'remainingSms' => $sender->remainingToday(ProspectionSend::CHANNEL_SMS),
            'simulation' => $sender->isSimulation(),
        ]);
    }
}
