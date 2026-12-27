<?php

namespace App\Controller;

use App\Entity\Devis;
use App\Entity\DevisLigne;
use App\Repository\DevisRepository;
use App\Repository\LeadRepository;
use App\Repository\TarifPrestationRepository;
use App\Service\ActivityLogService;
use App\Service\Devis\DevisCalcul;
use App\Service\Devis\DevisCalculator;
use App\Service\DevisPdfService;
use App\Service\EmailService;
use App\Service\StatusVocabulary;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/acquisition/devis')]
#[IsGranted('ROLE_ADMIN')]
class DevisController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(private readonly ActivityLogService $journal)
    {
    }

    #[Route('/nouveau/{leadId}', name: 'devis_nouveau')]
    public function nouveau(
        int $leadId,
        Request $request,
        LeadRepository $leadRepo,
        TarifPrestationRepository $tarifRepo,
        EntityManagerInterface $em,
        DevisCalculator $calculator,
        \App\Service\Devis\DevisNumero $numeros,
        \App\Service\Company\CompanySettingsProvider $company,
    ): Response {
        $lead = $leadRepo->find($leadId);
        if (!$lead) {
            throw $this->createNotFoundException('Lead introuvable');
        }

        $tarifs = $tarifRepo->findBy(['actif' => true], ['categorie' => 'ASC', 'nom' => 'ASC']);
        // Partie 3 : ordre de la grille de référence (≤ 45 m² avant 45–65 m²…), tarifs ajoutés ensuite.
        $ordre = array_flip(array_column(\App\Service\Tarif\TarifCatalog::ITEMS, 'code'));
        usort($tarifs, fn ($a, $b) => [$ordre[(string) $a->getCode()] ?? 999, (string) $a->getNom()] <=> [$ordre[(string) $b->getCode()] ?? 999, (string) $b->getNom()]);

        // Lecture unique des flash IA
        $flashBag = $request->getSession()->getFlashBag();
        $aiSuggestions = json_decode($flashBag->get('ai_suggestions')[0] ?? '[]', true) ?: [];
        $aiSummary = $flashBag->get('ai_summary')[0] ?? '';

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('devis_nouveau'.$lead->getId(), $request);
            $notes = trim((string) $request->request->get('notes', ''));
            $tarifIds = $request->request->all('tarif_id');
            $quantites = $request->request->all('quantite');

            // Calcul en centimes (E25) : prix toujours lu dans le tarif, jamais dans le navigateur.
            $paires = [];
            foreach ($tarifIds as $tarifId) {
                // Tarif désactivé (ou inconnu) : jamais retenu, même si le formulaire a été modifié.
                $tarif = $tarifRepo->find((int) $tarifId);
                // Lot 11, partie 6 : quantité lue par tarif (quantite[ID]). Chaque ligne du formulaire envoie
                // sa quantité, cochée ou non : les apparier par position décalait les quantités.
                $paires[] = [$tarif?->isActif() ? $tarif : null, $quantites[(int) $tarifId] ?? null];
            }
            $calcul = $calculator->calculer($paires, $request->request->get('discount', '0'));

            // Partie 2 a : logement et date prévue (facultatifs, vérifiés ici).
            $adresse = trim((string) $request->request->get('logement_adresse', ''));
            $surfaceBrute = trim((string) $request->request->get('logement_surface', ''));
            $surface = '' === $surfaceBrute ? null : filter_var($surfaceBrute, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
            $dateBrute = trim((string) $request->request->get('date_prevue', ''));
            $datePrevue = '' === $dateBrute ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $dateBrute);
            if ($datePrevue instanceof \DateTimeImmutable && $datePrevue->format('Y-m-d') !== $dateBrute) {
                $datePrevue = false; // 31 février : refusé, jamais reporté au mois suivant.
            }
            $erreur = $calcul->erreur ?? (mb_strlen($notes) > 5000 ? 'Les notes sont trop longues (5000 caractères maximum).' : null)
                ?? (mb_strlen($adresse) > 255 ? 'L’adresse du logement est trop longue (255 caractères maximum).' : null)
                ?? (false === $surface ? 'La surface doit être un nombre entier de m² (1 à 10 000).' : null)
                ?? (false === $datePrevue ? 'La date prévue n’est pas une date valide.' : null);
            if (null !== $erreur) {
                $this->addFlash('error', $erreur);

                return $this->redirectToRoute('devis_nouveau', ['leadId' => $lead->getId()]);
            }

            $devis = new Devis();
            $devis->setLead($lead);
            $devis->setStatus('brouillon');
            $devis->setCreatedAt(new \DateTimeImmutable());
            $devis->setNotes('' !== $notes ? $notes : null);
            $devis->setDiscount($calcul->remiseCentimes > 0 ? DevisCalcul::euros($calcul->remiseCentimes) : null);
            $reglages = $company->get();
            $devis->setValableJusquAu($devis->getCreatedAt()?->setTime(0, 0)->modify(sprintf('+%d days', $reglages->getQuoteValidityDays())));
            $devis->setConditions($reglages->getQuoteConditions());
            $devis->setLogementAdresse('' !== $adresse ? $adresse : null)->setLogementSurface($surface ?: null)->setDatePrevue($datePrevue ?: null);

            // Prix et description recopiés dans la ligne : un changement de tarif
            // ne modifie jamais un devis déjà créé.
            foreach ($calcul->lignes as $l) {
                $ligne = new DevisLigne();
                $ligne->setDevis($devis);
                $ligne->setTarifPrestation($l['tarif']);
                $ligne->setQuantite($l['quantite']);
                $ligne->setPrixUnitaire(DevisCalcul::euros($l['prixCentimes']));
                $ligne->setDescription($l['tarif']->getDescription());
                $ligne->setLibelle($l['tarif']->getNom())->setUnite($l['tarif']->getUnite());
                $devis->addDevisLigne($ligne);
                $em->persist($ligne);
            }

            // total = sous-total avant remise (les écrans affichent total - remise).
            $devis->setTotal(DevisCalcul::euros($calcul->sousTotalCentimes));
            // Numéro attribué et devis enregistré dans la même transaction (jamais deux fois le même numéro).
            $em->wrapInTransaction(function () use ($em, $devis, $numeros): void {
                $numeros->attribuer($devis);
                $em->persist($devis);
                $em->flush();
            });
            $this->journal->log('Devis créé', $lead->getCompanyName().' — '.number_format((float) $devis->getTotal(), 2, ',', ' ').' €', 'Devis '.$devis->getNumeroAffiche());

            $this->addFlash('success', 'Devis créé avec succès.');

            return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
        }

        // $aiSuggestions et $aiSummary déjà lus plus haut — on les passe directement
        return $this->render('devis/nouveau.html.twig', [
            'lead' => $lead,
            'tarifs' => $tarifs,
            'tarifCategories' => self::tarifCategories($tarifs),
            'aiSuggestions' => $aiSuggestions,
            'aiSummary' => $aiSummary,
        ]);
    }

    #[Route('/envoyer/{id}', name: 'devis_envoyer', methods: ['POST'])]
    public function envoyer(
        Devis $devis,
        Request $request,
        DevisPdfService $pdfService,
        EmailService $emailService,
        EntityManagerInterface $em,
    ): Response {
        $this->denyUnlessCsrf('envoyer'.$devis->getId(), $request);
        $lead = $devis->getLead();
        $email = $lead->getEmail();

        if (!$email) {
            $this->addFlash('error', 'Ce prospect n\'a pas d\'adresse email.');

            return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
        }

        try {
            $pdfContent = $pdfService->generer($devis);
            $emailService->sendDevis($email, $lead->getCompanyName(), $pdfContent, $devis->getNumeroAffiche());
        } catch (\Throwable $e) {
            // Délai, quota, erreur du fournisseur : statut inchangé, erreur visible.
            $this->addFlash('error', 'Le devis n\'a pas pu être envoyé (service d\'e-mail indisponible). Il reste « '.$devis->getStatus().' ». Réessayez plus tard.');

            return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
        }

        $oldStatus = $devis->getStatus();
        $devis->setStatus('envoye');
        $devis->setSentAt(new \DateTimeImmutable());

        $em->flush();
        $this->logDevis('Devis envoyé', $devis, $oldStatus, null);

        $this->addFlash('success', 'Devis envoyé à '.$email.' avec succès !');

        return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
    }

    #[Route('/apercu/{id}', name: 'devis_apercu')]
    public function apercu(Devis $devis, \App\Service\Prospection\QuoteReminderService $reminders, \App\Service\Company\CompanySettingsProvider $company, DevisPdfService $pdfService): Response
    {
        // Devis B : l'aperçu affiche le même gabarit que le PDF (templates/devis/_document.html.twig).
        return $this->render('devis/apercu.html.twig', $pdfService->variables($devis) + [
            'logo_web' => '/assets/images/logo-ovale-240.png',
            // Session 4, point A2 : dates des relances.
            'reminderDates' => $reminders->plannedDates($devis),
            'remindersEnabled' => $company->get()->isQuoteReminderEnabled(),
            // Partie 2 a : prévenir avant l'envoi si les coordonnées de Paramètres sont incomplètes.
            'coordonneesManquantes' => \App\Service\Devis\CoordonneesDevis::manquantes($company->get()),
        ]);
    }

    /** Session 4, point A2 : « Arrêter les relances ». */
    #[Route('/relances/{id}/arreter', name: 'devis_relances_arreter', methods: ['POST'])]
    public function arreterRelances(Devis $devis, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('relances'.$devis->getId(), $request);
        if (null === $devis->getReminderStoppedAt()) {
            $devis->stopReminders('Arrêtées à la main');
            $em->flush();
            $this->journal->log('Relances du devis arrêtées', 'Devis N°'.$devis->getId(), 'Devis n° '.$devis->getId());
        }
        $this->addFlash('success', 'Relances automatiques arrêtées pour ce devis.');

        return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
    }

    #[Route('/accepter/{id}', name: 'devis_accepter', methods: ['POST'])]
    public function accepter(Devis $devis, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('accepter'.$devis->getId(), $request);
        $oldStatus = $devis->getStatus();
        $oldLead = $devis->getLead()->getStatus();
        $devis->setStatus('accepte');

        $activity = new \App\Entity\LeadActivity();
        $activity->setLead($devis->getLead());
        $activity->setType('QUOTE');
        $activity->setResult('POSITIVE');
        $activity->setNote('Devis N°'.$devis->getId().' accepté — '.number_format($devis->getTotal(), 2, ',', ' ').' €');
        $em->persist($activity);

        $devis->getLead()->setStatus('CLIENT');
        $em->flush();
        $this->logDevis('Devis accepté', $devis, $oldStatus, $oldLead);

        $this->addFlash('success', 'Devis accepté ! Le prospect est maintenant CLIENT.');

        return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
    }

    #[Route('/refuser/{id}', name: 'devis_refuser', methods: ['POST'])]
    public function refuser(Devis $devis, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('refuser'.$devis->getId(), $request);
        $oldStatus = $devis->getStatus();
        $oldLead = $devis->getLead()->getStatus();
        $devis->setStatus('refuse');

        $activity = new \App\Entity\LeadActivity();
        $activity->setLead($devis->getLead());
        $activity->setType('QUOTE');
        $activity->setResult('NEGATIVE');
        $activity->setNote('Devis N°'.$devis->getId().' refusé.');
        $em->persist($activity);

        $devis->getLead()->setStatus('LOST');
        $em->flush();
        $this->logDevis('Devis refusé', $devis, $oldStatus, $oldLead);

        $this->addFlash('warning', 'Devis refusé. Le prospect est passé en « Perdu ».');

        return $this->redirectToRoute('devis_apercu', ['id' => $devis->getId()]);
    }

    #[Route('/pdf/{id}', name: 'devis_pdf')]
    public function pdf(Devis $devis, DevisPdfService $pdfService): Response
    {
        $pdfContent = $pdfService->generer($devis);

        return new Response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="devis-'.$devis->getId().'.pdf"',
        ]);
    }

    #[Route('/liste/{leadId}', name: 'devis_liste')]
    public function liste(int $leadId, LeadRepository $leadRepo, DevisRepository $devisRepo): Response
    {
        $lead = $leadRepo->find($leadId);
        if (!$lead) {
            throw $this->createNotFoundException('Lead introuvable');
        }

        return $this->render('devis/liste.html.twig', [
            'lead' => $lead,
            'devis' => $devisRepo->findBy(['lead' => $lead], ['createdAt' => 'DESC', 'id' => 'DESC']),
        ]);
    }

    /** Session 3, point 31 : statut du devis (et du prospect) avant / après dans l'historique. */
    /**
     * Session 4, point B8 : catégories connues dans l'ordre de la grille, puis toute
     * catégorie inconnue (sinon ses tarifs n'apparaissaient pas dans le formulaire).
     *
     * @param iterable<\App\Entity\TarifPrestation> $tarifs
     *
     * @return array<string, string>
     */
    public static function tarifCategories(iterable $tarifs): array
    {
        $categories = \App\Service\Tarif\TarifCatalog::CATEGORIES;
        $utilisees = [];
        foreach ($tarifs as $t) {
            $key = (string) $t->getCategorie();
            $categories[$key] ??= ucfirst(str_replace('_', ' ', $key));
            $utilisees[$key] = true;
        }

        // Partie 3 : pas de titre de catégorie vide (anciennes catégories, tarifs tous désactivés).
        return array_intersect_key($categories, $utilisees);
    }

    private function logDevis(string $action, Devis $devis, ?string $oldStatus, ?string $oldLeadStatus): void
    {
        $changes = [['field' => 'Statut du devis', 'old' => StatusVocabulary::devis($oldStatus), 'new' => StatusVocabulary::devis($devis->getStatus())]];
        $lead = $devis->getLead();
        if (null !== $oldLeadStatus && $oldLeadStatus !== $lead?->getStatus()) {
            $changes[] = ['field' => 'Statut du prospect', 'old' => StatusVocabulary::lead($oldLeadStatus), 'new' => StatusVocabulary::lead($lead?->getStatus())];
        }
        $this->journal->log($action, (string) $lead?->getCompanyName(), 'Devis n° '.$devis->getId(), $changes);
    }
}
