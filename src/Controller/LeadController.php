<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Form\LeadType;
use App\Repository\LeadCategoryRepository;
use App\Repository\LeadRepository;
use App\Service\ActivityLogService;
use App\Service\GooglePlacesService;
use App\Service\MistralService;
use App\Service\Prospection\OppositionService;
use App\Service\ScoringService;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/acquisition/leads')]
#[IsGranted('ROLE_ADMIN')]
class LeadController extends AbstractController
{
    use CsrfGuardTrait;

    /** Q2 a (28/12/2026) : étapes affichées, dans l'ordre ; au plus 50 prospects par colonne, puis « Voir plus » (point 5). */
    public const ETAPES = ['NEW', 'CONTACTED', 'DISCUSSION', 'QUOTE_SENT', 'TO_FOLLOW_UP', 'CLIENT', 'LOST'];
    public const PAR_COLONNE = 50;

    /**
     * Q2 a « Liste, avec bascule Étapes » (28/12/2026) : la liste par défaut ; ?vue=etapes montre les colonnes
     * (remplace l'ancienne page Kanban). Recherche par nom, contact, ville ou e-mail ; filtres repliés.
     */
    #[Route('', name: 'app_leads')]
    public function index(LeadRepository $repo, LeadCategoryRepository $categoryRepo, Request $request, PaginatorInterface $paginator, \Psr\Log\LoggerInterface $journal): Response
    {
        $status = $request->query->get('status');
        $status = Lead::isValidStatus($status) ? $status : null;
        $city = $request->query->get('city');
        $categoryId = $request->query->get('category');
        $scoreMin = $request->query->get('score_min');
        $scoreMin = is_numeric($scoreMin) ? $scoreMin : null;
        $followUp = $request->query->get('follow_up');
        $followUp = is_string($followUp) && false !== \DateTimeImmutable::createFromFormat('!Y-m-d', $followUp) ? $followUp : null;
        $texte = trim((string) $request->query->get('q', ''));
        $vue = 'etapes' === $request->query->get('vue') ? 'etapes' : 'liste';

        $leads = null;
        $colonnes = [];
        $erreur = false;
        try {
            if ('etapes' === $vue) {
                foreach (self::ETAPES as $etape) {
                    $qb = $repo->findWithFiltersQueryBuilder($etape, $city, $categoryId, $scoreMin, $followUp, $texte);
                    $total = (int) (clone $qb)->select('COUNT(l.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
                    $colonnes[$etape] = ['total' => $total, 'leads' => $qb->setMaxResults(self::PAR_COLONNE)->getQuery()->getResult()];
                }
            } else {
                $leads = $paginator->paginate($repo->findWithFiltersQuery($status, $city, $categoryId, $scoreMin, $followUp, $texte), max(1, $request->query->getInt('page', 1)), 20);
            }
        } catch (\Throwable $e) {
            $journal->error('Liste des prospects non chargée', ['exception' => $e]);
            $erreur = true;
        }

        return $this->render('lead/index.html.twig', [
            'vue' => $vue,
            'leads' => $leads,
            'colonnes' => $colonnes,
            'erreur' => $erreur,
            'categories' => $categoryRepo->findAll(),
            'filtres' => array_filter(['status' => $status, 'city' => $city, 'category' => $categoryId, 'score_min' => $scoreMin, 'follow_up' => $followUp, 'q' => '' !== $texte ? $texte : null], static fn ($v) => null !== $v && '' !== $v),
        ]);
    }

    #[Route('/new', name: 'app_lead_new')]
    public function new(Request $request, EntityManagerInterface $em, LeadCategoryRepository $categoryRepo, ActivityLogService $logger, \App\Service\Acquisition\Doublons $doublons): Response
    {
        $lead = new Lead();
        $form = $this->createForm(LeadType::class, $lead, [
            'categories' => $categoryRepo->findAll(),
        ]);
        $form->handleRequest($request);

        // SUITE B4 : doublon probable (e-mail, téléphone, site, nom proche) : on le montre, et on ne crée qu'après « Créer quand même ».
        $trouves = $form->isSubmitted() && $form->isValid() ? $doublons->pourLead($lead) : [];
        if ([] !== $trouves && !$request->request->getBoolean('doublon_confirme')) {
            return $this->render('lead/new.html.twig', ['form' => $form, 'doublons' => $trouves], new Response(null, 422));
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($lead);
            $em->flush();
            $logger->log('Lead créé', $lead->getCompanyName().' — '.$lead->getCity());
            $this->addFlash('success', 'Prospect créé avec succès.');

            return $this->redirectToRoute('app_leads');
        }

        return $this->render('lead/new.html.twig', ['form' => $form]);
    }

    #[Route('/search', name: 'app_lead_search')]
    public function search(Request $request, GooglePlacesService $places, \App\Service\Acquisition\Doublons $doublons): Response
    {
        $query = $request->query->get('query', '');
        $city = $request->query->get('city', '');
        $ignoreKnown = $request->query->getBoolean('ignore_known');
        $ignoreClients = $request->query->getBoolean('ignore_clients');
        $ignoreLost = $request->query->getBoolean('ignore_lost');
        $results = null;
        $skipped = 0;

        if ($query && $city) {
            $raw = $places->searchPlaces($query, $city);
            // SUITE B9 : panne ou limite du jour dites clairement (les résultats déjà obtenus restent affichés).
            $rapport = $places->rapport();
            if (null !== $rapport['erreur']) {
                $this->addFlash('error', $rapport['erreur']);
            }
            if ($rapport['limite_atteinte']) {
                $this->addFlash('warning', 'Limite d’appels du jour atteinte : seuls les résultats déjà gardés en mémoire sont affichés. Réessayez demain, ou augmentez RECHERCHE_LIEUX_MAX_PAR_JOUR.');
            }

            // SUITE B4 : prospect déjà connu (même nom nettoyé, même site, ou nom proche), sans charger toutes les fiches.
            $results = [];
            foreach ($raw as $place) {
                $connus = $doublons->chercher(['nom' => $place['name'], 'site' => $place['website'] ?? null, 'telephone' => $place['phone'] ?? null]);
                $isDuplicate = [] !== $connus;

                // J27 — Marque le doublon
                $place['duplicate'] = $isDuplicate;
                $place['connu'] = $connus[0] ?? null;

                // J25 — Filtres
                if ($isDuplicate) {
                    $status = $connus[0]['statut'];

                    $skip = false;
                    if ($ignoreKnown) {
                        $skip = true;
                    }
                    if ($ignoreClients && 'CLIENT' === $status) {
                        $skip = true;
                    }
                    if ($ignoreLost && 'LOST' === $status) {
                        $skip = true;
                    }

                    if ($skip) {
                        ++$skipped;
                        continue;
                    }
                }

                $results[] = $place;
            }
        }

        return $this->render('lead/search.html.twig', [
            'quota' => $places->quotaDuJour(),
            'results' => $results,
            'query' => $query,
            'city' => $city,
            'skipped' => $skipped,
            'ignoreKnown' => $ignoreKnown,
            'ignoreClients' => $ignoreClients,
            'ignoreLost' => $ignoreLost,
        ]);
    }

    #[Route('/import', name: 'app_lead_import', methods: ['POST'])]
    public function import(Request $request, EntityManagerInterface $em, LeadCategoryRepository $categoryRepo, ActivityLogService $logger, ScoringService $scoring): Response
    {
        $this->denyUnlessCsrf('lead_import', $request);
        $name = $request->request->get('name');
        $address = $request->request->get('address');
        $rating = $request->request->get('rating');
        $reviews = $request->request->get('reviews');
        $city = $request->request->get('city');
        $query = $request->request->get('query');

        // Cherche la catégorie correspondante
        $categoryName = match (true) {
            str_contains($query, 'airbnb') => 'Conciergerie Airbnb',
            str_contains($query, 'locative') => 'Gestion locative',
            str_contains($query, 'immobilière') => 'Agence immobilière',
            str_contains($query, 'hôtellerie') => 'Hôtellerie',
            str_contains($query, 'immobiliers') => 'Services immobiliers',
            str_contains($query, 'professionnel') => 'Ménage professionnel',
            str_contains($query, 'particulier') => 'Ménage particulier',
            default => 'Location saisonnière',
        };

        $category = $categoryRepo->findOneBy(['name' => $categoryName]);

        $lead = new Lead();
        $lead->setCompanyName($name);
        $lead->setCity($city);
        $lead->setSource('Google Places');
        $lead->setGoogleRating($rating ? (float) $rating : null);
        $lead->setGoogleReviews($reviews ? (int) $reviews : null);
        $lead->setCategory($category);

        // Calcul score automatique
        $lead->setScore($scoring->calculate($lead));

        $em->persist($lead);
        $em->flush();

        $logger->log('Lead importé', $name.' — '.$city);
        $this->addFlash('success', $name.' importé avec succès. Score : '.$lead->getScore());

        return $this->redirectToRoute('app_lead_search', [
            'query' => $query,
            'city' => $city,
        ]);
    }

    #[Route('/rescore-all', name: 'app_leads_rescore_all', methods: ['POST'])]
    public function rescoreAll(Request $request, LeadRepository $repo, EntityManagerInterface $em, ScoringService $scoring, ActivityLogService $logger): Response
    {
        $this->denyUnlessCsrf('lead_rescore_all', $request);
        // SUITE B3 : mêmes réglages pour tous, parcours par paquets (2 000 prospects sans tout garder en mémoire).
        $reglages = $scoring->reglages();
        $count = 0;
        foreach ($em->createQuery('SELECT l FROM '.Lead::class.' l ORDER BY l.id')->toIterable() as $lead) {
            $lead->setScore($scoring->calculate($lead, $reglages));
            if (0 === ++$count % 200) {
                $em->flush();
            }
        }
        $em->flush();
        $logger->log('Recalcul global scores', $count.' prospects mis à jour');
        $this->addFlash('success', $count.' scores recalculés.');

        return $this->redirectToRoute('app_leads');
    }

    #[Route('/{id}/summarize', name: 'app_lead_summarize', methods: ['POST'])]
    public function summarize(Lead $lead, Request $request, MistralService $mistral): Response
    {
        $this->denyUnlessCsrf('lead_summarize'.$lead->getId(), $request);
        $category = $lead->getCategory()?->getName() ?? 'inconnue';
        $city = $lead->getCity() ?? 'inconnue';
        $score = $lead->getScore();
        $status = $lead->getStatus();
        $activities = $lead->getLeadActivities()->count();

        $prompt = "Voici un prospect commercial : entreprise '$category' à $city, score $score/100, statut $status, $activities action(s) enregistrée(s). Fais une synthèse en 3 lignes maximum : qui est ce prospect, où il en est, et quel est ton conseil pour la prochaine action commerciale. Sois direct et pratique.";

        $summary = $mistral->generate($prompt);
        if (MistralService::failed($summary)) {
            $this->addFlash('error', $summary);

            return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
        }

        $this->addFlash('ai_summary', $summary);

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    #[Route('/{id}/ai-suggest', name: 'app_lead_ai_suggest', methods: ['POST'])]
    public function aiSuggest(Lead $lead, Request $request, MistralService $mistral, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('lead_ai_suggest'.$lead->getId(), $request);
        $category = $lead->getCategory()?->getName() ?? 'conciergerie';
        $city = $lead->getCity() ?? 'votre ville';

        // Session 4, revue finale : la liste vient des tarifs en base (avant : noms d'une
        // ancienne grille écrits en dur, que plus aucun tarif ne portait).
        $names = [];
        foreach ($em->getRepository(\App\Entity\TarifPrestation::class)->findBy(['sur_devis' => false, 'actif' => true], ['id' => 'ASC']) as $tarif) {
            $names[] = (string) $tarif->getNom();
        }
        $list = implode(', ', array_map(fn (string $n) => "'".str_replace("'", '’', $n)."'", $names));
        $prompt = "Pour une entreprise de type '$category' à $city, quelles prestations de ménage Airbnb recommandes-tu parmi cette liste exacte : $list. Réponds UNIQUEMENT avec un JSON de ce format, sans aucun texte avant ou après : {\"suggestions\": [\"nom exact 1\", \"nom exact 2\"], \"explication\": \"2 phrases max\"}";

        $raw = $mistral->generate($prompt);
        $data = MistralService::failed($raw) ? null : json_decode($raw, true);
        $suggestions = is_array($data) && is_array($data['suggestions'] ?? null)
            // Seuls les noms d'un vrai tarif sont gardés (réponse de l'IA = donnée extérieure).
            ? array_values(array_intersect(array_filter($data['suggestions'], 'is_string'), $names))
            : null;
        if (null === $suggestions) {
            // Panne, quota, délai dépassé ou réponse illisible : rien n'est pré-coché, on le dit.
            $this->addFlash('error', MistralService::failed($raw) ? $raw : 'La réponse de l\'IA est illisible : aucune prestation suggérée.');

            return $this->redirectToRoute('devis_nouveau', ['leadId' => $lead->getId()]);
        }

        $this->addFlash('ai_summary', is_string($data['explication'] ?? null) ? $data['explication'] : 'Suggestions générées.');
        $this->addFlash('ai_suggestions', json_encode($suggestions));

        return $this->redirectToRoute('devis_nouveau', ['leadId' => $lead->getId()]);
    }

    /** SUITE B6 : aperçu de la conversion (propriétaire, logement, doublons évités), sans rien enregistrer. */
    #[Route('/{id}/convert/apercu', name: 'app_lead_convert_apercu', methods: ['GET'])]
    public function convertApercu(Lead $lead, Request $request, \App\Service\Acquisition\ConversionClient $conversion): Response
    {
        return $this->json($conversion->apercu($lead, $request->query->all()));
    }

    /**
     * SUITE B6 : conversion guidée. Les champs envoyés (prenom, nom, email, telephone, logement_nom, logement_adresse,
     * logement_ville) remplacent ceux pré-remplis. Aucun accès n'est envoyé : le lien part depuis Utilisateurs.
     */
    #[Route('/{id}/convert', name: 'app_lead_convert', methods: ['POST'])]
    public function convert(Lead $lead, Request $request, \App\Service\Acquisition\ConversionClient $conversion): Response
    {
        $this->denyUnlessCsrf('lead_convert'.$lead->getId(), $request);
        $saisie = array_intersect_key($request->request->all(), array_flip(['prenom', 'nom', 'email', 'telephone', 'logement_nom', 'logement_adresse', 'logement_ville']));
        try {
            $r = $conversion->convertir($lead, $saisie);
        } catch (\DomainException $e) {
            $this->addFlash('error', 'Conversion impossible : '.$e->getMessage());

            return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
        }
        $this->addFlash('success', sprintf('%s converti en client (%s, logement « %s »). Aucun lien d\'activation n\'a été envoyé : envoyez-le depuis Utilisateurs quand vous le décidez.',
            $lead->getCompanyName(), $r['cree'] ? 'compte créé' : 'compte existant repris', $r['logement']->getName()));

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    /** Ancienne page Kanban : remplacée par la vue « Étapes » de la liste (Q2 a). */
    #[Route('/kanban', name: 'app_leads_kanban')]
    public function kanban(): Response
    {
        return $this->redirectToRoute('app_leads', ['vue' => 'etapes'], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/{id}/kanban-status', name: 'app_lead_kanban_status', methods: ['POST'])]
    public function kanbanStatus(Lead $lead, Request $request, EntityManagerInterface $em, ActivityLogService $logger): Response
    {
        $this->denyUnlessCsrf('lead_kanban', $request);
        $data = json_decode($request->getContent(), true);
        $newStatus = $data['status'] ?? null;

        if (!Lead::isValidStatus($newStatus)) {
            return $this->json(['success' => false, 'error' => 'Statut inconnu.'], 400);
        }

        // SUITE B2 : raison obligatoire pour « Perdu ».
        $raison = trim((string) ($data['raison'] ?? ''));
        if ('LOST' === $newStatus && 'LOST' !== $lead->getStatus() && '' === $raison) {
            return $this->json(['success' => false, 'error' => 'Indiquez pourquoi ce prospect est perdu.'], 400);
        }
        if ('LOST' === $newStatus && '' !== $raison) {
            $lead->setLostReason($raison)->setNextFollowUp(null)->setNextAction(null);
        }

        if ($newStatus) {
            $oldStatus = $lead->getStatus();
            $lead->setStatus($newStatus);
            $em->flush();
            $logger->log('Statut changé via Kanban', $lead->getCompanyName().' → '.\App\Service\StatusVocabulary::lead($newStatus), 'Prospect n° '.$lead->getId(),
                [['field' => 'Statut', 'old' => \App\Service\StatusVocabulary::lead($oldStatus), 'new' => \App\Service\StatusVocabulary::lead($newStatus)]]);
        }

        return $this->json(['success' => true]);
    }

    #[Route('/{id}/do-not-contact', name: 'app_lead_do_not_contact', methods: ['POST'])]
    public function doNotContact(Lead $lead, Request $request, OppositionService $opposition): Response
    {
        $this->denyUnlessCsrf('lead_do_not_contact'.$lead->getId(), $request);
        $opposition->opposeLead($lead, 'bouton administrateur');
        $this->addFlash('success', $lead->getCompanyName().' ne sera plus contacté (liste d\'opposition).');

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    #[Route('/{id}', name: 'app_lead_show')]
    public function show(Lead $lead, ScoringService $scoring): Response
    {
        // Point E29 : détail du score sur la fiche.
        return $this->render('lead/show.html.twig', [
            'lead' => $lead,
            'scoreDetail' => $scoring->explain($lead),
            'scoreRecalcule' => $scoring->calculate($lead),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_lead_edit')]
    public function edit(Lead $lead, Request $request, EntityManagerInterface $em, LeadCategoryRepository $categoryRepo, ActivityLogService $logger): Response
    {
        $form = $this->createForm(LeadType::class, $lead, [
            'categories' => $categoryRepo->findAll(),
        ]);
        $before = self::leadSnapshot($lead);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            // Session 3, point 31 : avant / après ; pour les coordonnées et les notes, seul le fait qu'elles ont changé est noté.
            $changes = array_map(static fn (array $c) => in_array($c['field'], self::LEAD_PRIVATE_FIELDS, true) ? ['field' => $c['field'], 'old' => null, 'new' => 'modifié'] : $c,
                ActivityLogService::diff($before, self::leadSnapshot($lead)));
            $logger->log('Prospect modifié', $lead->getCompanyName(), 'Prospect n° '.$lead->getId(), $changes);
            $this->addFlash('success', 'Prospect modifié.');

            return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
        }

        return $this->render('lead/edit.html.twig', ['form' => $form, 'lead' => $lead]);
    }

    #[Route('/{id}/status/{status}', name: 'app_lead_status', methods: ['POST'])]
    public function changeStatus(Lead $lead, string $status, Request $request, EntityManagerInterface $em, ActivityLogService $logger): Response
    {
        $this->denyUnlessCsrf('lead_status'.$lead->getId(), $request);
        if (!Lead::isValidStatus($status)) {
            $this->addFlash('error', 'Statut inconnu.');

            return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
        }
        // SUITE B2 : raison obligatoire pour « Perdu ».
        $raison = trim((string) $request->request->get('raison'));
        if ('LOST' === $status && 'LOST' !== $lead->getStatus() && '' === $raison) {
            $this->addFlash('error', 'Indiquez pourquoi ce prospect est perdu.');

            return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
        }
        if ('LOST' === $status && '' !== $raison) {
            $lead->setLostReason($raison)->setNextFollowUp(null)->setNextAction(null);
        }
        $oldStatus = $lead->getStatus();
        $lead->setStatus($status);
        $em->flush();
        $logger->log('Statut lead modifié', $lead->getCompanyName().' → '.\App\Service\StatusVocabulary::lead($status), 'Prospect n° '.$lead->getId(),
            [['field' => 'Statut', 'old' => \App\Service\StatusVocabulary::lead($oldStatus), 'new' => \App\Service\StatusVocabulary::lead($status)]]);
        $this->addFlash('success', 'Statut mis à jour.');
        // Q2 : « Étape suivante » depuis la vue Étapes y ramène.
        if ('etapes' === $request->request->get('retour')) {
            return $this->redirectToRoute('app_leads', ['vue' => 'etapes']);
        }

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    #[Route('/{id}/activity/new', name: 'app_lead_activity_new', methods: ['GET', 'POST'])]
    public function newActivity(Lead $lead, Request $request, EntityManagerInterface $em, ActivityLogService $logger, \App\Service\Acquisition\ProchaineAction $prochaine): Response
    {
        $activity = new \App\Entity\LeadActivity();
        $activity->setLead($lead);

        $form = $this->createForm(\App\Form\LeadActivityType::class, $activity);
        $form->handleRequest($request);

        // SUITE B2 : un résultat « Négatif » rend le prospect perdu : la note sert de raison, elle est obligatoire.
        if ($form->isSubmitted() && 'NEGATIVE' === $activity->getResult() && '' === trim((string) $activity->getNote())) {
            $form->get('note')->addError(new \Symfony\Component\Form\FormError('Indiquez pourquoi ce prospect est perdu.'));
        }
        if ($form->isSubmitted() && $form->isValid()) {
            // Changement de statut automatique (J12)
            $result = $activity->getResult();
            if ('QUOTE' === $activity->getType()) {
                $lead->setStatus('QUOTE_SENT');
            } elseif ('POSITIVE' === $result && 'CONTACTED' === $lead->getStatus()) {
                $lead->setStatus('DISCUSSION');
            } elseif ('NEGATIVE' === $result) {
                $lead->setStatus('LOST');
            } elseif ('CALLBACK' === $result) {
                $lead->setStatus('TO_FOLLOW_UP');
            } elseif ('NEW' === $lead->getStatus()) {
                $lead->setStatus('CONTACTED');
            }

            // SUITE B2 : prochaine action. La date saisie passe toujours avant ; sinon une action est proposée,
            // modifiable sur la fiche. Perdu : aucune action, raison gardée.
            $suggestion = $prochaine->suggerer((string) $activity->getType(), $result);
            if ('LOST' === $lead->getStatus()) {
                $lead->setLostReason($activity->getNote())->setNextFollowUp(null)->setNextAction(null);
            } elseif ($activity->getFollowUpDate()) {
                $lead->setNextFollowUp($activity->getFollowUpDate())->setNextAction($suggestion['libelle'] ?? 'Relancer');
            } elseif (null !== $suggestion && !in_array($lead->getStatus(), ['CLIENT', Lead::STATUS_HORS_ZONE], true)) {
                $lead->setNextFollowUp(\DateTime::createFromImmutable($suggestion['date']))->setNextAction($suggestion['libelle']);
                $this->addFlash('info', sprintf('Prochaine action proposée : %s le %s. Vous pouvez la changer sur la fiche.', $suggestion['libelle'], $suggestion['date']->format('d/m/Y')));
            }

            $em->persist($activity);
            $em->flush();

            $logger->log('Action lead', $lead->getCompanyName().' — '.$activity->getType());
            $this->addFlash('success', 'Action enregistrée.');

            return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
        }

        return $this->render('lead/activity_new.html.twig', [
            'lead' => $lead,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/activity/{activityId}/delete', name: 'app_lead_activity_delete', methods: ['POST'])]
    public function deleteActivity(Lead $lead, int $activityId, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('delete_activity_'.$activityId, $request);
        $activity = $em->getRepository(\App\Entity\LeadActivity::class)->find($activityId);
        if ($activity && $activity->getLead() === $lead) {
            $em->remove($activity);
            $em->flush();
            $this->addFlash('success', 'Action supprimée.');
        }

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    #[Route('/{id}/notes', name: 'app_lead_notes', methods: ['POST'])]
    public function updateNotes(Lead $lead, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('lead_notes'.$lead->getId(), $request);
        $notes = $request->request->get('notes');
        $lead->setNotes($notes);
        $em->flush();
        $this->addFlash('success', 'Notes mises à jour.');

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    /** Session 3, point 31 : champs dont la valeur n'est pas recopiée dans l'historique. */
    private const LEAD_PRIVATE_FIELDS = ['Contact', 'Téléphone', 'E-mail', 'Notes'];

    /** @return array<string, scalar|null> */
    private static function leadSnapshot(Lead $lead): array
    {
        return [
            'Entreprise' => $lead->getCompanyName(),
            'Contact' => $lead->getContactName(),
            'Téléphone' => $lead->getPhone(),
            'E-mail' => $lead->getEmail(),
            'Ville' => $lead->getCity(),
            'Site web' => $lead->getWebsite(),
            'Note Google' => $lead->getGoogleRating(),
            'Avis Google' => $lead->getGoogleReviews(),
            'Airbnb' => $lead->hasAirbnb(),
            'Catégorie' => $lead->getCategory()?->getName(),
            'Type' => $lead->getProspectType(),
            'Statut' => \App\Service\StatusVocabulary::lead($lead->getStatus()),
            'Notes' => $lead->getNotes(),
            'Prochaine relance' => $lead->getNextFollowUp()?->format('d/m/Y'),
        ];
    }
}
