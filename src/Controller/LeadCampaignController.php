<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ProspectionSend;
use App\Repository\LeadRepository;
use App\Service\ActivityLogService;
use App\Service\MistralService;
use App\Service\Prospection\ProspectionSender;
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
        ProspectionSender $sender,
        EntityManagerInterface $em,
        ActivityLogService $logger,
        MistralService $mistral,
    ): Response {
        $lead = $repo->find($id) ?? throw $this->createNotFoundException('Prospect introuvable.');

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_email'.$lead->getId(), $request);
            $subject = $request->request->get('subject');
            $body = $request->request->get('body');

            // Génération IA
            if ($request->request->get('generate_ai')) {
                $category = $lead->getCategory()?->getName() ?? 'conciergerie';
                $city = $lead->getCity() ?? 'votre ville';
                $prompt = "Écris un email de prospection professionnel et personnalisé pour proposer des services de ménage Airbnb à une entreprise de type '$category' située à $city. Signe avec 'L\'équipe DP Services'. Email direct, chaleureux, 150 mots max. Donne uniquement l'email sans commentaires.";
                // SUITE B7 : le texte reste un brouillon relu, sans chiffre, avis ni promesse inventés.
                $prompt .= ' '.\App\Service\Acquisition\ModelesMessages::REGLES_IA;

                $aiBody = $mistral->generate($prompt);
                if (MistralService::failed($aiBody)) {
                    $this->addFlash('error', $aiBody);

                    return $this->redirectToRoute('app_lead_email', ['id' => $lead->getId()]);
                }

                return $this->render('lead_campaign/email.html.twig', [
                    'lead' => $lead,
                    'aiBody' => $aiBody,
                    'aiSubject' => 'Nos services de ménage Airbnb — '.$city,
                ]);
            }

            if ($request->request->get('confirmed')) {
                $send = $sender->sendEmail($lead, (string) $subject, (string) $body);
                if ($this->recordOutcome($send, $lead, 'EMAIL', 'Email : '.$subject, $em, $logger)) {
                    return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
                }
            }

            return $this->render('lead_campaign/email_confirm.html.twig', [
                'lead' => $lead,
                'subject' => $subject,
                'body' => $body,
            ]);
        }

        return $this->render('lead_campaign/email.html.twig', ['lead' => $lead, 'blockReason' => $sender->blockReason($lead, ProspectionSend::CHANNEL_EMAIL), 'simulation' => $sender->isSimulation()]);
    }

    #[Route('/sms/{id}', name: 'app_lead_sms', methods: ['GET', 'POST'])]
    public function sendSms(
        int $id,
        Request $request,
        LeadRepository $repo,
        ProspectionSender $sender,
        EntityManagerInterface $em,
        ActivityLogService $logger,
        MistralService $mistral,
    ): Response {
        $lead = $repo->find($id) ?? throw $this->createNotFoundException('Prospect introuvable.');

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_sms'.$lead->getId(), $request);
            $message = $request->request->get('message');

            // Génération IA
            if ($request->request->get('generate_ai')) {
                $category = $lead->getCategory()?->getName() ?? 'conciergerie';
                $city = $lead->getCity() ?? 'votre ville';
                $prompt = "Écris un SMS de prospection pour proposer des services de ménage Airbnb à une entreprise de type '$category' à $city. Maximum 160 caractères. SMS direct et professionnel. Donne uniquement le texte du SMS sans commentaires.";
                $prompt .= ' '.\App\Service\Acquisition\ModelesMessages::REGLES_IA;

                $aiMessage = $mistral->generate($prompt);
                if (MistralService::failed($aiMessage)) {
                    $this->addFlash('error', $aiMessage);

                    return $this->redirectToRoute('app_lead_sms', ['id' => $lead->getId()]);
                }

                return $this->render('lead_campaign/sms.html.twig', [
                    'lead' => $lead,
                    'aiMessage' => mb_substr($aiMessage, 0, 160),
                ]);
            }

            if ($request->request->get('confirmed')) {
                $send = $sender->sendSms($lead, (string) $message);
                if ($this->recordOutcome($send, $lead, 'SMS', 'SMS', $em, $logger)) {
                    return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
                }
            }

            return $this->render('lead_campaign/sms_confirm.html.twig', [
                'lead' => $lead,
                'message' => $message,
            ]);
        }

        return $this->render('lead_campaign/sms.html.twig', ['lead' => $lead, 'blockReason' => $sender->blockReason($lead, ProspectionSend::CHANNEL_SMS), 'simulation' => $sender->isSimulation()]);
    }

    #[Route('/group-email', name: 'app_lead_group_email', methods: ['GET', 'POST'])]
    public function groupEmail(
        Request $request,
        LeadRepository $repo,
        ProspectionSender $sender,
        ActivityLogService $logger,
        EntityManagerInterface $em,
    ): Response {
        // SUITE B5 : les demandes reçues par la vitrine ne sont jamais proposées dans un envoi groupé.
        $leads = $repo->createQueryBuilder('l')->andWhere('l.source IS NULL OR l.source NOT LIKE :vitrine')->setParameter('vitrine', 'vitrine%')
            ->orderBy('l.companyName')->getQuery()->getResult();

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_group', $request);
            $subject = $request->request->get('subject');
            $body = $request->request->get('body');
            $leadIds = $request->request->all('lead_ids');

            if ($request->request->get('confirmed') && !empty($leadIds)) {
                $counts = [ProspectionSend::STATUS_SENT => 0, ProspectionSend::STATUS_SIMULATED => 0, ProspectionSend::STATUS_BLOCKED => 0, ProspectionSend::STATUS_ERROR => 0];
                foreach ($repo->findBy(['id' => $leadIds]) as $lead) {
                    $send = $sender->sendEmail($lead, (string) $subject, (string) $body, 'group');
                    ++$counts[$send->getStatus()];
                    if (in_array($send->getStatus(), [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED], true)) {
                        $this->addActivity($lead, 'EMAIL', $send, 'Email groupé : '.$subject, $em);
                    }
                }
                $em->flush();

                $summary = sprintf('%d envoyé(s), %d simulé(s), %d bloqué(s), %d en erreur. Détail dans le journal de prospection.', $counts['sent'], $counts['simulated'], $counts['blocked'], $counts['error']);
                $logger->log('Email groupé', $summary);
                $this->addFlash($counts['blocked'] + $counts['error'] > 0 ? 'warning' : 'success', $summary);

                return $this->redirectToRoute('app_leads');
            }

            if ($request->request->get('preview')) {
                $leadIds = $request->request->all('lead_ids');

                return $this->render('lead_campaign/group_email_confirm.html.twig', [
                    'leads' => $repo->findBy(['id' => $leadIds]),
                    'subject' => $subject,
                    'body' => $body,
                    'leadIds' => $leadIds,
                ]);
            }
        }

        // Q2 : les prospects choisis dans la liste arrivent déjà cochés (?ids[]=…) ; rien n'est envoyé sans confirmation.
        $choisis = array_map('intval', array_filter((array) $request->query->all('ids'), 'is_numeric'));

        return $this->render('lead_campaign/group_email.html.twig', ['choisis' => $choisis, 'leads' => $leads, 'remaining' => $sender->remainingToday(ProspectionSend::CHANNEL_EMAIL), 'simulation' => $sender->isSimulation()]);
    }

    /**
     * Traduit le résultat d'un envoi en message et en historique. Vrai si quelque chose est parti (ou simulé).
     */
    private function recordOutcome(ProspectionSend $send, Lead $lead, string $type, string $note, EntityManagerInterface $em, ActivityLogService $logger): bool
    {
        switch ($send->getStatus()) {
            case ProspectionSend::STATUS_SENT:
            case ProspectionSend::STATUS_SIMULATED:
                $this->addActivity($lead, $type, $send, $note, $em);
                $em->flush();
                $simulated = ProspectionSend::STATUS_SIMULATED === $send->getStatus();
                $logger->log($simulated ? $type.' simulé' : $type.' envoyé', (string) $lead->getCompanyName());
                $this->addFlash('success', ($simulated ? 'Mode simulation : rien n\'est parti. ' : 'Envoyé à ').$lead->getCompanyName());

                return true;
            case ProspectionSend::STATUS_BLOCKED:
                $this->addFlash('error', 'Envoi bloqué : '.$send->getReason());

                return false;
            default:
                $this->addFlash('error', (string) $send->getReason());

                return false;
        }
    }

    private function addActivity(Lead $lead, string $type, ProspectionSend $send, string $note, EntityManagerInterface $em): void
    {
        $activity = new LeadActivity();
        $activity->setLead($lead);
        $activity->setType($type);
        $activity->setResult(ProspectionSend::STATUS_SIMULATED === $send->getStatus() ? 'simulated' : 'sent');
        $activity->setNote(mb_substr($note, 0, 250));
        $em->persist($activity);
        if (in_array($lead->getStatus(), ['NEW', 'TO_FOLLOW_UP'], true)) {
            $lead->setStatus('CONTACTED');
        }
    }
}
