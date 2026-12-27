<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Service\NotificationService;
use App\Service\ScoringService;
use App\Service\Site\AmbiancePhotos;
use App\Service\Site\SitePhotoLibrary;
use App\Service\Site\VitrineProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * LOT 8 : vitrine publique.
 * - Non publiée (par défaut) : les visiteurs arrivent sur la connexion, comme avant ; l'administrateur
 *   la voit en aperçu (/vitrine/apercu), non indexé par Google, envoi du formulaire désactivé.
 * - Publiée : la page s'affiche aux visiteurs ; une personne connectée va toujours à son espace.
 * - Demande de devis : jeton CSRF, case piège pour les robots, délai minimal, limite d'envois par connexion,
 *   pas de doublon sur 24 h, accord RGPD obligatoire. Elle crée un prospect (acquisition existante) et prévient
 *   les administrateurs dans l'application. Aucun e-mail ni SMS n'est envoyé.
 */
class HomeController extends AbstractController
{
    public function __construct(private readonly \App\Service\Vitrine\VitrineRetention $retention)
    {
    }

    private const DELAI_MIN_SECONDES = 3;
    /** Lot 11, partie 5 : nom enregistré à la place de celui du visiteur, en démonstration seulement. */
    public const NOM_DEMO = 'Visiteur de la démonstration';

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(Request $request, VitrineProvider $vitrine, SitePhotoLibrary $photos, AmbiancePhotos $ambiance): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }
        if (!$vitrine->estPubliee()) {
            return $this->redirectToRoute('app_login');
        }

        return $this->page($request, $vitrine, $photos, $ambiance, false);
    }

    #[Route('/vitrine/apercu', name: 'app_vitrine_preview', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function preview(Request $request, VitrineProvider $vitrine, SitePhotoLibrary $photos, AmbiancePhotos $ambiance): Response
    {
        return $this->page($request, $vitrine, $photos, $ambiance, true);
    }

    /**
     * LOT 12 (A1) : mentions légales et confidentialité, sur leur propre page (plus sur l'accueil). Visibles si la
     * vitrine est publiée ; sinon aperçu pour l'administrateur (non indexé), connexion pour les autres. Sur la démo :
     * aucune fausse mention, la page « À propos de cette démo » à la place.
     */
    #[Route('/mentions-legales', name: 'app_vitrine_mentions', methods: ['GET'])]
    public function mentions(VitrineProvider $vitrine, \App\Service\Demo\DemoSite $demo): Response
    {
        if ($demo->actif()) {
            return $this->redirectToRoute('app_vitrine_demo');
        }
        $publiee = $vitrine->estPubliee();
        if (!$publiee && !$this->isGranted('ROLE_ADMIN')) {
            // Comme « / » : une personne connectée va à son espace, un visiteur à la connexion.
            return $this->redirectToRoute(null !== $this->getUser() ? 'app_dashboard' : 'app_login');
        }
        $reponse = $this->render('vitrine/mentions.html.twig', [
            'v' => $vitrine->get(),
            'entreprise' => $vitrine->entreprise(),
            'conservation_mois' => $this->retention->active() ? \App\Service\Vitrine\VitrineRetention::MOIS : null,
            'apercu' => !$publiee,
            'noindex' => !$publiee,
        ]);
        if (!$publiee) {
            $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $reponse;
    }

    /** LOT 12 (A1) : démonstration seulement (404 sur le vrai site). */
    #[Route('/a-propos-de-la-demo', name: 'app_vitrine_demo', methods: ['GET'])]
    public function aProposDemo(VitrineProvider $vitrine, \App\Service\Demo\DemoSite $demo): Response
    {
        if (!$demo->actif()) {
            throw new NotFoundHttpException();
        }

        return $this->render('vitrine/a_propos_demo.html.twig', [
            'entreprise' => $vitrine->entreprise(),
            'nom_demo' => self::NOM_DEMO,
            'noindex' => true,
        ]);
    }

    #[Route('/devis', name: 'app_vitrine_quote', methods: ['POST'])]
    public function quote(
        Request $request,
        VitrineProvider $vitrine,
        SitePhotoLibrary $photos,
        AmbiancePhotos $ambiance,
        EntityManagerInterface $em,
        ScoringService $scoring,
        NotificationService $notifications,
        \App\Service\Vitrine\VitrineAlerteAdmins $alerte,
        \App\Service\Demo\DemoSite $demo,
        #[Autowire(service: 'limiter.vitrine_devis_ip')] RateLimiterFactory $limiteIp,
    ): Response {
        // Pas de formulaire public tant que la vitrine n'est pas publiée ; et une personne connectée n'en a pas besoin.
        if (null !== $this->getUser() || !$vitrine->estPubliee()) {
            throw new NotFoundHttpException();
        }
        $r = $request->request;
        $retour = $this->redirectToRoute('app_home', ['_fragment' => 'devis']);
        if (!$this->isCsrfTokenValid('vitrine_devis', (string) $r->get('_token'))) {
            $this->addFlash('vitrine_erreur', 'La page était ouverte depuis trop longtemps. Merci de renvoyer votre demande.');

            return $retour;
        }
        // Robots : case cachée remplie ou envoi trop rapide. Même réponse qu'un envoi réussi, rien n'est gardé.
        $debut = (int) $r->get('t', 0);
        if ('' !== trim((string) $r->get('site_web', '')) || $debut <= 0 || time() - $debut < self::DELAI_MIN_SECONDES) {
            $this->addFlash('vitrine_ok', $this->merci($vitrine));

            return $retour;
        }
        if (!$limiteIp->create((string) $request->getClientIp())->consume()->isAccepted()) {
            $this->addFlash('vitrine_erreur', 'Plusieurs demandes ont déjà été envoyées depuis cette connexion. Merci de réessayer dans une heure.');

            return $retour;
        }

        $cp = preg_replace('/\s+/', '', (string) $r->get('cp', '')) ?? '';
        $valeurs = [
            'cp' => $cp,
            'nom' => trim((string) $r->get('nom', '')),
            'telephone' => trim((string) $r->get('telephone', '')),
            'email' => trim((string) $r->get('email', '')),
            'besoin' => trim((string) $r->get('besoin', '')),
        ];
        $horsZone = 1 === preg_match('/^\d{5}$/', $cp) && false === $vitrine->couvre($cp);

        $erreurs = [];
        if (1 !== preg_match('/^\d{5}$/', $cp)) {
            $erreurs['cp'] = 'Indiquez le code postal du logement (5 chiffres).';
        }
        if ($horsZone) {
            // Hors zone : on ne garde l'e-mail qu'avec l'accord du visiteur.
            if ('1' !== $r->get('accord')) {
                $this->addFlash('vitrine_ok', 'C’est noté. Nous n’avons gardé aucune information.');

                return $this->redirectToRoute('app_home', ['cp' => $cp, '_fragment' => 'devis']);
            }
            if (false === filter_var($valeurs['email'], \FILTER_VALIDATE_EMAIL) || mb_strlen($valeurs['email']) > 180) {
                $erreurs['email'] = 'Indiquez une adresse e-mail valide.';
            }
        } else {
            if ('' === $valeurs['nom'] || mb_strlen($valeurs['nom']) > 120) {
                $erreurs['nom'] = 'Indiquez votre nom (120 caractères au plus).';
            }
            if ('' !== $valeurs['email'] && (false === filter_var($valeurs['email'], \FILTER_VALIDATE_EMAIL) || mb_strlen($valeurs['email']) > 180)) {
                $erreurs['email'] = 'Cette adresse e-mail n’est pas valide.';
            }
            $chiffres = preg_replace('/\D/', '', $valeurs['telephone']) ?? '';
            if ('' !== $valeurs['telephone'] && (\strlen($chiffres) < 9 || \strlen($chiffres) > 15 || mb_strlen($valeurs['telephone']) > 20)) {
                $erreurs['telephone'] = 'Ce numéro de téléphone n’est pas valide.';
            }
            if ('' === $valeurs['email'] && '' === $valeurs['telephone']) {
                $erreurs['telephone'] = 'Indiquez un téléphone ou un e-mail pour que nous puissions vous répondre.';
            }
            if (mb_strlen($valeurs['besoin']) > 2000) {
                $erreurs['besoin'] = 'Votre message est trop long (2 000 caractères au plus).';
            }
            if ('1' !== $r->get('accord')) {
                $erreurs['accord'] = 'Cochez la case pour que nous puissions utiliser vos coordonnées pour ce devis.';
            }
        }
        if ([] !== $erreurs) {
            return $this->page($request, $vitrine, $photos, $ambiance, false, $valeurs, $erreurs, new Response(null, 422));
        }
        // Lot 11, partie 5 : en démonstration, ni coordonnées ni message ne sont gardés (seul le code postal,
        // pour montrer la demande dans l'acquisition). Le visiteur en est prévenu sur le formulaire.
        $enDemo = $demo->actif();
        if ($enDemo) {
            $valeurs = ['cp' => $cp, 'nom' => self::NOM_DEMO, 'telephone' => '', 'email' => '', 'besoin' => ''];
        }

        // Pas de doublon : même e-mail ou même téléphone déjà reçu de la vitrine dans les 24 dernières heures.
        $source = $horsZone ? 'vitrine-hors-zone' : 'vitrine';
        if (!$this->dejaRecu($em, $valeurs['email'], $valeurs['telephone'])) {
            $lead = new Lead();
            $nom = $horsZone && !$enDemo ? $valeurs['email'] : $valeurs['nom'];
            $lead->setCompanyName(mb_substr($nom, 0, 255));
            $lead->setContactName($horsZone ? null : mb_substr($valeurs['nom'], 0, 255));
            $lead->setEmail('' !== $valeurs['email'] ? $valeurs['email'] : null);
            $lead->setPhone($horsZone || '' === $valeurs['telephone'] ? null : $valeurs['telephone']);
            $lead->setCity($cp);
            $lead->setSource($source);
            $lead->setStatus($horsZone ? Lead::STATUS_HORS_ZONE : 'NEW');
            $quand = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('d/m/Y à H:i');
            $lead->setNotes($horsZone
                ? 'Hors zone (code postal '.$cp.') : souhaite être prévenu si le secteur est couvert. Accord donné sur la vitrine le '.$quand.'.'
                : ('' !== $valeurs['besoin'] ? $valeurs['besoin']."\n\n" : '').'Demande de devis envoyée depuis la vitrine le '.$quand.', avec accord pour être recontacté.');
            $lead->setScore($scoring->calculate($lead));
            $em->persist($lead);
            $em->flush();
            $notifications->notifyAdmins(
                'lead',
                $horsZone ? 'Vitrine : un visiteur hors zone ('.$cp.') souhaite être prévenu.' : 'Vitrine : nouvelle demande de devis de '.$valeurs['nom'].' ('.$cp.').',
                $this->generateUrl('app_lead_show', ['id' => $lead->getId()]),
            );
            // Partie 5 : e-mail aux administrateurs en plus de la notification (réglable dans Paramètres).
            $alerte->envoyer($lead, $horsZone);
        }
        $this->addFlash('vitrine_ok', ($horsZone ? 'Merci, nous vous écrirons si nous intervenons un jour dans votre secteur.' : $this->merci($vitrine)).($enDemo ? ' Démonstration : seul le code postal a été gardé.' : ''));

        return $retour;
    }

    /**
     * @param array<string, string> $valeurs
     * @param array<string, string> $erreurs
     */
    private function page(Request $request, VitrineProvider $vitrine, SitePhotoLibrary $photos, AmbiancePhotos $ambiance, bool $apercu, array $valeurs = [], array $erreurs = [], ?Response $reponse = null): Response
    {
        $v = $vitrine->get();
        $cp = $valeurs['cp'] ?? preg_replace('/\s+/', '', (string) $request->query->get('cp', '')) ?? '';
        $cpValide = 1 === preg_match('/^\d{5}$/', $cp);
        // null : zone vide (formulaire tout de suite) ; true / false : dans la zone ou non.
        $zone = $cpValide ? $vitrine->couvre($cp) : null;
        $avant = $photos->paire($v->getPaireAvant());
        $apres = $photos->paire($v->getPaireApres());

        $reponse = $this->render('vitrine/index.html.twig', [
            'v' => $v,
            'entreprise' => $vitrine->entreprise(),
            'conservation_mois' => $this->retention->active() ? \App\Service\Vitrine\VitrineRetention::MOIS : null,
            'apercu' => $apercu,
            'manquantes' => $apercu ? $vitrine->mentionsManquantes($v) : [],
            'photos' => $ambiance->serie(),
            'paire' => null !== $avant && null !== $apres ? ['avant' => $avant, 'apres' => $apres] : null,
            'cp' => $cp,
            'cp_valide' => $cpValide,
            'cp_erreur' => '' !== $cp && !$cpValide ? 'Indiquez les 5 chiffres du code postal.' : null,
            'zone' => $zone,
            'zone_vide' => [] === $v->getZoneCodes(),
            'valeurs' => $valeurs,
            'erreurs' => $erreurs,
            't' => time(),
        ], $reponse);
        // Aperçu (et vitrine non publiée) : jamais indexé.
        if ($apercu) {
            $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $reponse;
    }

    private function merci(VitrineProvider $vitrine): string
    {
        // LOT 12 (A4) : même phrase que sur la page (Vitrine::getPhraseReponse(), « Réponse sous 24 h »),
        // jamais « Nous vous répondrons Réponse sous 24 h ».
        $phrase = $vitrine->get()->getPhraseReponse();
        if (null === $phrase) {
            return 'Merci, votre demande est bien reçue. Nous vous répondrons dès que possible.';
        }

        return 'Merci, votre demande est bien reçue. '.$phrase.'.';
    }

    private function dejaRecu(EntityManagerInterface $em, string $email, string $telephone): bool
    {
        $qb = $em->createQueryBuilder()->select('COUNT(l.id)')->from(Lead::class, 'l')
            ->where('l.source IN (:sources)')->andWhere('l.createdAt > :depuis')
            ->setParameter('sources', ['vitrine', 'vitrine-hors-zone'])->setParameter('depuis', new \DateTimeImmutable('-24 hours'));
        $ou = [];
        if ('' !== $email) {
            $ou[] = 'LOWER(l.email) = :email';
            $qb->setParameter('email', mb_strtolower($email));
        }
        if ('' !== $telephone) {
            $ou[] = 'l.phone = :tel';
            $qb->setParameter('tel', $telephone);
        }
        if ([] === $ou) {
            return false;
        }
        $qb->andWhere(implode(' OR ', $ou));

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }
}
