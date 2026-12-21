<?php

namespace App\Controller;

use App\Entity\Devis;
use App\Entity\DevisLigne;
use App\Repository\LeadRepository;
use App\Repository\TarifPrestationRepository;
use App\Repository\DevisRepository;
use App\Service\DevisPdfService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Service\EmailService;

#[Route('/acquisition/devis')]
#[IsGranted('ROLE_ADMIN')]
class DevisController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('/nouveau/{leadId}', name: 'devis_nouveau')]
public function nouveau(
    int $leadId,
    Request $request,
    LeadRepository $leadRepo,
    TarifPrestationRepository $tarifRepo,
    EntityManagerInterface $em
): Response {
    $lead = $leadRepo->find($leadId);
    if (!$lead) {
        throw $this->createNotFoundException('Lead introuvable');
    }

    $tarifs = $tarifRepo->findBy([], ['categorie' => 'ASC', 'nom' => 'ASC']);

    // Lecture unique des flash IA
    $flashBag      = $request->getSession()->getFlashBag();
    $aiSuggestions = json_decode($flashBag->get('ai_suggestions')[0] ?? '[]', true) ?: [];
    $aiSummary     = $flashBag->get('ai_summary')[0] ?? '';

    if ($request->isMethod('POST')) {
        $this->denyUnlessCsrf('devis_nouveau'.$lead->getId(), $request);
        $devis = new Devis();
        $devis->setLead($lead);
        $devis->setStatus('brouillon');
        $devis->setCreatedAt(new \DateTimeImmutable());
        $devis->setNotes($request->request->get('notes'));
        $devis->setDiscount((float) $request->request->get('discount', 0) ?: null);

        $total = 0;
        $tarifIds  = $request->request->all('tarif_id');
        $quantites = $request->request->all('quantite');

        foreach ($tarifIds as $i => $tarifId) {
            $qte = (int)($quantites[$i] ?? 1);
            if ($qte <= 0) continue;

            $tarif = $tarifRepo->find($tarifId);
            if (!$tarif) continue;

            $ligne = new DevisLigne();
            $ligne->setDevis($devis);
            $ligne->setTarifPrestation($tarif);
            $ligne->setQuantite($qte);
            $ligne->setPrixUnitaire($tarif->getPrix());
            $ligne->setDescription($tarif->getDescription());

            $total += $tarif->getPrix() * $qte;
            $devis->addDevisLigne($ligne);
            $em->persist($ligne);
        }

        $devis->setTotal($total);
        $em->persist($devis);
        $em->flush();

        $this->addFlash('success', 'Devis créé avec succès.');
        return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
    }

    // $aiSuggestions et $aiSummary déjà lus plus haut — on les passe directement
    return $this->render('devis/nouveau.html.twig', [
        'lead'          => $lead,
        'tarifs'        => $tarifs,
        'aiSuggestions' => $aiSuggestions,
        'aiSummary'     => $aiSummary,
    ]);
}


    #[Route('/envoyer/{id}', name: 'devis_envoyer', methods: ['POST'])]
    public function envoyer(
    Devis $devis,
    Request $request,
    DevisPdfService $pdfService,
    EmailService $emailService,
    EntityManagerInterface $em
    ): Response {
    $this->denyUnlessCsrf('envoyer'.$devis->getId(), $request);
    $lead = $devis->getLead();
    $email = $lead->getEmail();

    if (!$email) {
        $this->addFlash('error', 'Ce prospect n\'a pas d\'adresse email.');
        return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
    }

    $pdfContent = $pdfService->generer($devis);
    $emailService->sendDevis($email, $lead->getCompanyName(), $pdfContent, $devis->getId());

    $devis->setStatus('envoye');
    $devis->setSentAt(new \DateTimeImmutable());

    $em->flush();

    $this->addFlash('success', 'Devis envoyé à ' . $email . ' avec succès !');
    return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
}

    #[Route('/apercu/{id}', name: 'devis_apercu')]
    public function apercu(Devis $devis): Response
    {
        return $this->render('devis/apercu.html.twig', [
            'devis' => $devis,
        ]);
    }
    #[Route('/accepter/{id}', name: 'devis_accepter', methods: ['POST'])]
public function accepter(Devis $devis, Request $request, EntityManagerInterface $em): Response
{
    $this->denyUnlessCsrf('accepter'.$devis->getId(), $request);
    $devis->setStatus('accepte');

    $activity = new \App\Entity\LeadActivity();
    $activity->setLead($devis->getLead());
    $activity->setType('devis');
    $activity->setResult('positif');
    $activity->setNote('Devis N°' . $devis->getId() . ' accepté — ' . number_format($devis->getTotal(), 2, ',', ' ') . ' €');
    $em->persist($activity);

    $devis->getLead()->setStatus('CLIENT');
    $em->flush();

    $this->addFlash('success', 'Devis accepté ! Le prospect est maintenant CLIENT.');
    return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
}

#[Route('/refuser/{id}', name: 'devis_refuser', methods: ['POST'])]
public function refuser(Devis $devis, Request $request, EntityManagerInterface $em): Response
{
    $this->denyUnlessCsrf('refuser'.$devis->getId(), $request);
    $devis->setStatus('refuse');

    $activity = new \App\Entity\LeadActivity();
    $activity->setLead($devis->getLead());
    $activity->setType('devis');
    $activity->setResult('negatif');
    $activity->setNote('Devis N°' . $devis->getId() . ' refusé.');
    $em->persist($activity);

    $devis->getLead()->setStatus('PERDU');
    $em->flush();

    $this->addFlash('warning', 'Devis refusé. Le prospect est passé en PERDU.');
    return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
}

    #[Route('/pdf/{id}', name: 'devis_pdf')]
    public function pdf(Devis $devis, DevisPdfService $pdfService): Response
    {
        $pdfContent = $pdfService->generer($devis);

        return new Response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="devis-' . $devis->getId() . '.pdf"',
        ]);
    }

    #[Route('/liste/{leadId}', name: 'devis_liste')]
    public function liste(int $leadId, LeadRepository $leadRepo): Response
    {
        $lead = $leadRepo->find($leadId);
        if (!$lead) {
            throw $this->createNotFoundException('Lead introuvable');
        }

        return $this->render('devis/liste.html.twig', [
            'lead' => $lead,
            'devis' => $lead->getDevis(),
        ]);
    }
}