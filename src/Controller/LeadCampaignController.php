<?php

namespace App\Controller;

use App\Entity\LeadActivity;
use App\Repository\LeadRepository;
use App\Service\LeadEmailService;
use App\Service\LeadSmsService;
use App\Service\ActivityLogService;
use App\Service\MistralService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/acquisition/campaign')]
#[IsGranted('ROLE_ADMIN')]
class LeadCampaignController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('/email/{id}', name: 'app_lead_email', methods: ['GET', 'POST'])]
    public function sendEmail(
        int $id,
        Request $request,
        LeadRepository $repo,
        LeadEmailService $emailService,
        EntityManagerInterface $em,
        ActivityLogService $logger,
        MistralService $mistral
    ): Response {
        $lead = $repo->find($id) ?? throw $this->createNotFoundException('Prospect introuvable.');

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_email'.$lead->getId(), $request);
            $subject = $request->request->get('subject');
            $body    = $request->request->get('body');

            // Génération IA
            if ($request->request->get('generate_ai')) {
                $category = $lead->getCategory()?->getName() ?? 'conciergerie';
                $city     = $lead->getCity() ?? 'votre ville';
                $prompt   = "Écris un email de prospection professionnel et personnalisé pour proposer des services de ménage Airbnb à une entreprise de type '$category' située à $city. Signe avec 'L\'équipe DP Services'. Email direct, chaleureux, 150 mots max. Donne uniquement l'email sans commentaires.";

                $aiBody = $mistral->generate($prompt);

                return $this->render('lead_campaign/email.html.twig', [
                    'lead'      => $lead,
                    'aiBody'    => $aiBody,
                    'aiSubject' => 'Nos services de ménage Airbnb — ' . $city,
                ]);
            }

            if ($request->request->get('confirmed')) {
                try {
                    $emailService->sendProspectionEmail($lead, $subject, $body);

                    $activity = new LeadActivity();
                    $activity->setLead($lead);
                    $activity->setType('EMAIL');
                    $activity->setResult('sent');
                    $activity->setNote('Email envoyé : ' . $subject);
                    $em->persist($activity);

                    $lead->setStatus('CONTACTED');
                    $em->flush();

                    $logger->log('Email envoyé', $lead->getCompanyName());
                    $this->addFlash('success', 'Email envoyé à ' . $lead->getCompanyName());
                    return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
                } catch (\Throwable $e) {
                    $this->addFlash('error', 'Erreur : ' . $e->getMessage());
                }
            }

            return $this->render('lead_campaign/email_confirm.html.twig', [
                'lead'    => $lead,
                'subject' => $subject,
                'body'    => $body,
            ]);
        }

        return $this->render('lead_campaign/email.html.twig', ['lead' => $lead]);
    }

    #[Route('/sms/{id}', name: 'app_lead_sms', methods: ['GET', 'POST'])]
    public function sendSms(
        int $id,
        Request $request,
        LeadRepository $repo,
        LeadSmsService $smsService,
        EntityManagerInterface $em,
        ActivityLogService $logger,
        MistralService $mistral
    ): Response {
        $lead = $repo->find($id) ?? throw $this->createNotFoundException('Prospect introuvable.');

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_sms'.$lead->getId(), $request);
            $message = $request->request->get('message');

            // Génération IA
            if ($request->request->get('generate_ai')) {
                $category = $lead->getCategory()?->getName() ?? 'conciergerie';
                $city     = $lead->getCity() ?? 'votre ville';
                $prompt   = "Écris un SMS de prospection pour proposer des services de ménage Airbnb à une entreprise de type '$category' à $city. Maximum 160 caractères. SMS direct et professionnel. Donne uniquement le texte du SMS sans commentaires.";

                $aiMessage = $mistral->generate($prompt);

                return $this->render('lead_campaign/sms.html.twig', [
                    'lead'      => $lead,
                    'aiMessage' => substr($aiMessage, 0, 160),
                ]);
            }

            if ($request->request->get('confirmed')) {
                try {
                    $smsService->sendSms($lead, $message);

                    $activity = new LeadActivity();
                    $activity->setLead($lead);
                    $activity->setType('SMS');
                    $activity->setResult('sent');
                    $activity->setNote('SMS envoyé');
                    $em->persist($activity);

                    $lead->setStatus('CONTACTED');
                    $em->flush();

                    $logger->log('SMS envoyé', $lead->getCompanyName());
                    $this->addFlash('success', 'SMS envoyé à ' . $lead->getCompanyName());
                    return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
                } catch (\Throwable $e) {
                    $this->addFlash('error', 'Erreur : ' . $e->getMessage());
                }
            }

            return $this->render('lead_campaign/sms_confirm.html.twig', [
                'lead'    => $lead,
                'message' => $message,
            ]);
        }

        return $this->render('lead_campaign/sms.html.twig', ['lead' => $lead]);
    }

    #[Route('/group-email', name: 'app_lead_group_email', methods: ['GET', 'POST'])]
    public function groupEmail(
        Request $request,
        LeadRepository $repo,
        LeadEmailService $emailService,
        ActivityLogService $logger,
        EntityManagerInterface $em
    ): Response {
        $leads = $repo->findAll();

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_group', $request);
            $subject = $request->request->get('subject');
            $body    = $request->request->get('body');
            $leadIds = $request->request->all('lead_ids');

            if ($request->request->get('confirmed') && !empty($leadIds)) {
                $selectedLeads = $repo->findBy(['id' => $leadIds]);
                $sent = $emailService->sendGroupEmail($selectedLeads, $subject, $body);

                foreach ($selectedLeads as $lead) {
                    $activity = new LeadActivity();
                    $activity->setLead($lead);
                    $activity->setType('EMAIL');
                    $activity->setResult('sent');
                    $activity->setNote('Email groupé : ' . $subject);
                    $em->persist($activity);
                    $lead->setStatus('CONTACTED');
                }
                $em->flush();

                $logger->log('Email groupé envoyé', $sent . ' emails envoyés');
                $this->addFlash('success', $sent . ' emails envoyés avec succès.');
                return $this->redirectToRoute('app_leads');
            }

            if ($request->request->get('preview')) {
                $leadIds = $request->request->all('lead_ids');
                return $this->render('lead_campaign/group_email_confirm.html.twig', [
                    'leads'   => $repo->findBy(['id' => $leadIds]),
                    'subject' => $subject,
                    'body'    => $body,
                    'leadIds' => $leadIds,
                ]);
            }
        }

        return $this->render('lead_campaign/group_email.html.twig', ['leads' => $leads]);
    }
}