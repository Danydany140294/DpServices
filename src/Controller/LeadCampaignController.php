<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ModeleMessage;
use App\Entity\ProspectionSend;
use App\Repository\LeadRepository;
use App\Service\Acquisition\ModelesMessages;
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

    /**
     * Q6 a « Texte puis aperçu » (28/12/2026) : un seul écran pour écrire au prospect, modèles en pastilles, variables,
     * aperçu réel et, quand l'envoi est bloqué, la liste des contrôles de la proposition b. Les variables ({prenom}…)
     * sont remplies par le serveur juste avant l'envoi ; une variable restée vide bloque toujours l'envoi.
     */
    #[Route('/email/{id}', name: 'app_lead_email', methods: ['GET', 'POST'])]
    public function sendEmail(int $id, Request $request, LeadRepository $repo, ProspectionSender $sender, EntityManagerInterface $em, ActivityLogService $logger, MistralService $mistral, ModelesMessages $modeles): Response
    {
        $lead = $repo->find($id) ?? throw $this->createNotFoundException('Prospect introuvable.');
        $city = $lead->getCity() ?? 'votre ville';
        $objet = 'Nos services de ménage Airbnb — '.$city;
        $corps = "Bonjour,\n\nNous sommes DP Services, spécialistes du ménage Airbnb à ".$lead->getCity().".\n\nNous proposons des prestations de ménage professionnel pour les conciergeries et gestionnaires de locations courte durée.\n\nSeriez-vous intéressé(e) par un devis gratuit ?\n\nCordialement,\nL'équipe DP Services";
        $ia = false;

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_email'.$lead->getId(), $request);
            $objet = (string) $request->request->get('subject');
            $corps = (string) $request->request->get('body');

            if ($request->request->get('generate_ai')) {
                $category = $lead->getCategory()?->getName() ?? 'conciergerie';
                $prompt = "Écris un email de prospection professionnel et personnalisé pour proposer des services de ménage Airbnb à une entreprise de type '$category' située à $city. Signe avec 'L\'équipe DP Services'. Email direct, chaleureux, 150 mots max. Donne uniquement l'email sans commentaires.";
                // SUITE B7 : le texte reste un brouillon relu, sans chiffre, avis ni promesse inventés.
                $prompt .= ' '.ModelesMessages::REGLES_IA;
                $aiBody = $mistral->generate($prompt);
                if (MistralService::failed($aiBody)) {
                    $this->addFlash('error', $aiBody);

                    return $this->redirectToRoute('app_lead_email', ['id' => $lead->getId()]);
                }
                $objet = 'Nos services de ménage Airbnb — '.$city;
                $corps = $aiBody;
                $ia = true;
            } elseif ($request->request->get('confirmed')) {
                $r = $modeles->rendre($objet, $corps, $lead);
                $send = $sender->sendEmail($lead, (string) $r['objet'], $r['corps']);
                if ($this->recordOutcome($send, $lead, 'EMAIL', 'Email : '.$r['objet'], $em, $logger)) {
                    return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
                }
            }
        }

        return $this->ecrire($lead, ProspectionSend::CHANNEL_EMAIL, $objet, $corps, $ia, $sender, $modeles, $em);
    }

    #[Route('/sms/{id}', name: 'app_lead_sms', methods: ['GET', 'POST'])]
    public function sendSms(int $id, Request $request, LeadRepository $repo, ProspectionSender $sender, EntityManagerInterface $em, ActivityLogService $logger, MistralService $mistral, ModelesMessages $modeles): Response
    {
        $lead = $repo->find($id) ?? throw $this->createNotFoundException('Prospect introuvable.');
        $city = $lead->getCity() ?? 'votre ville';
        $corps = 'Bonjour, DP Services propose des prestations de ménage Airbnb à '.$lead->getCity().'. Intéressé(e) ? Répondez OUI.';
        $ia = false;

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('campaign_sms'.$lead->getId(), $request);
            $corps = (string) $request->request->get('message');

            if ($request->request->get('generate_ai')) {
                $category = $lead->getCategory()?->getName() ?? 'conciergerie';
                $prompt = "Écris un SMS de prospection pour proposer des services de ménage Airbnb à une entreprise de type '$category' à $city. Maximum 160 caractères. SMS direct et professionnel. Donne uniquement le texte du SMS sans commentaires.";
                $prompt .= ' '.ModelesMessages::REGLES_IA;
                $aiMessage = $mistral->generate($prompt);
                if (MistralService::failed($aiMessage)) {
                    $this->addFlash('error', $aiMessage);

                    return $this->redirectToRoute('app_lead_sms', ['id' => $lead->getId()]);
                }
                $corps = mb_substr($aiMessage, 0, 160);
                $ia = true;
            } elseif ($request->request->get('confirmed')) {
                $send = $sender->sendSms($lead, $modeles->rendre(null, $corps, $lead)['corps']);
                if ($this->recordOutcome($send, $lead, 'SMS', 'SMS', $em, $logger)) {
                    return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
                }
            }
        }

        return $this->ecrire($lead, ProspectionSend::CHANNEL_SMS, null, $corps, $ia, $sender, $modeles, $em);
    }

    private function ecrire(Lead $lead, string $canal, ?string $objet, string $corps, bool $ia, ProspectionSender $sender, ModelesMessages $modeles, EntityManagerInterface $em): Response
    {
        $sms = ProspectionSend::CHANNEL_SMS === $canal;
        $liste = $em->getRepository(ModeleMessage::class)->findBy(['canal' => $sms ? ModeleMessage::SMS : ModeleMessage::EMAIL], ['nom' => 'ASC']);

        return $this->render('lead_campaign/ecrire.html.twig', [
            'lead' => $lead,
            'canal' => $sms ? 'sms' : 'email',
            'objet' => $objet,
            'corps' => $corps,
            'ia' => $ia,
            'apercu' => $modeles->rendre($objet, $corps, $lead),
            'valeurs' => $modeles->valeursPour($lead),
            'modeles' => $liste,
            'controles' => $sender->controles($lead, $canal),
            // Ce qui bloque quel que soit le texte (type, opposition, plafond…) ; le texte lui-même (vide, variable non
            // remplie) est vérifié en direct sur la page, puis à nouveau par le serveur au moment de l'envoi.
            'blockReason' => $sender->blockReason($lead, $canal, 'Objet', 'Texte'),
            'simulation' => $sender->isSimulation(),
        ]);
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
