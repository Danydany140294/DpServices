<?php

namespace App\Service\Site;

use App\Entity\ModeleMessage;
use App\Entity\TarifPrestation;
use App\Entity\User;
use App\Service\AppMode;
use App\Service\Company\CompanySettingsProvider;
use App\Service\ScoringService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * SUITE E : le vrai site installé « en attente », et ce qui manque pour ouvrir.
 *
 * Deux listes :
 *  - « en attente » : ce qui doit rester vrai tant que je n'ouvre pas (vitrine non publiée donc non indexée,
 *    envois simulés, un seul compte administrateur, pas en mode démonstration) ;
 *  - « pour ouvrir » : ce qui manque le jour où j'ouvre (coordonnées, mentions légales, envoi des e-mails, clés,
 *    tarifs, villes de la zone…).
 *
 * Aucune valeur secrète n'est rendue : seulement « renseignée » ou « absente ».
 */
final class EtatMiseEnLigne
{
    public const OK = 'ok';
    public const MANQUE = 'manque';
    public const ATTENTION = 'attention';
    public const FACULTATIF = 'facultatif';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AppMode $appMode,
        private readonly VitrineProvider $vitrine,
        private readonly CompanySettingsProvider $entreprise,
        private readonly ScoringService $score,
        #[Autowire('%env(bool:PROSPECTION_SIMULATION)%')]
        private readonly bool $prospectionSimulee,
        #[Autowire('%env(default::MAILER_DSN)%')]
        private readonly ?string $mailerDsn = null,
        #[Autowire('%env(default::BREVO_API_KEY)%')]
        private readonly ?string $cleBrevo = null,
        #[Autowire('%env(default::MISTRAL_API_KEY)%')]
        private readonly ?string $cleMistral = null,
    ) {
    }

    /**
     * @return array{ouvert: bool, en_attente: list<array{cle: string, libelle: string, etat: string, detail: string}>,
     *               pour_ouvrir: list<array{cle: string, libelle: string, etat: string, detail: string}>,
     *               resume: array{prets: int, manquants: int, facultatifs: int}}
     */
    public function etat(): array
    {
        $publiee = $this->vitrine->estPubliee();
        $simule = $this->appMode->isExternalSimulated();
        $admins = $this->nombreAdministrateurs();

        $attente = [
            $this->ligne('demo', 'Ce site n’est pas la démonstration', !$this->appMode->isDemo() ? self::OK : self::ATTENTION,
                $this->appMode->isDemo() ? 'Le mode démonstration est actif (DEMO_MODE=1) : données fictives, remises à zéro.' : 'DEMO_MODE=0.'),
            $this->ligne('vitrine', 'Vitrine non publiée', $publiee ? self::ATTENTION : self::OK,
                $publiee ? 'La vitrine est visible de tous.' : 'Les visiteurs arrivent sur la page de connexion.'),
            $this->ligne('indexation', 'Site non indexé par les moteurs de recherche', $publiee ? self::ATTENTION : self::OK,
                $publiee ? 'La vitrine publiée peut être indexée.' : 'Les pages publiques portent « noindex » tant que la vitrine n’est pas publiée.'),
            $this->ligne('envois', 'Envois simulés (e-mails, SMS, appels Google et Mistral)', $simule ? self::OK : self::ATTENTION,
                $simule ? 'Rien ne part vraiment (EXTERNAL_SIMULATION=1).' : 'Les vrais envois sont actifs.'),
            $this->ligne('prospection', 'Prospection simulée', $this->prospectionSimulee || $this->appMode->isDemo() ? self::OK : self::ATTENTION,
                $this->prospectionSimulee || $this->appMode->isDemo() ? 'Aucun message de prospection ne part (PROSPECTION_SIMULATION=1).' : 'Les messages de prospection partent vraiment.'),
            $this->ligne('admin', 'Un seul compte administrateur', 1 === $admins ? self::OK : (0 === $admins ? self::MANQUE : self::ATTENTION),
                0 === $admins ? 'Aucun administrateur actif : créez-le avec app:create-admin.' : sprintf('%d administrateur%s actif%2$s.', $admins, $admins > 1 ? 's' : '')),
        ];

        $c = $this->entreprise->get();
        $coord = array_keys(array_filter([
            'nom' => '' === trim($c->getName()),
            'téléphone' => '' === trim((string) $c->getPhone()),
            'e-mail' => '' === trim((string) $c->getEmail()),
            'adresse' => '' === trim((string) $c->getAddress()),
            'SIRET' => '' === trim((string) $c->getSiret()),
        ]));
        $mentions = $this->vitrine->mentionsManquantes($this->vitrine->get());
        $dsn = trim((string) $this->mailerDsn);
        $mailOk = '' !== $dsn && !str_starts_with($dsn, 'null://');
        $tarifs = (int) $this->em->createQueryBuilder()->select('COUNT(t.id)')->from(TarifPrestation::class, 't')
            ->where('t.actif = true')->getQuery()->getSingleScalarResult();
        $villes = \count($this->score->reglages()->valeurs['villes']);
        $modeles = (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(ModeleMessage::class, 'm')->getQuery()->getSingleScalarResult();
        $conservation = $c->getProspectConservationMois();

        $ouvrir = [
            $this->ligne('coordonnees', 'Coordonnées de l’entreprise (Paramètres)', [] === $coord ? self::OK : self::MANQUE,
                [] === $coord ? 'Nom, téléphone, e-mail, adresse et SIRET renseignés.' : 'À remplir : '.implode(', ', $coord).'.'),
            $this->ligne('mentions', 'Mentions légales de la vitrine', [] === $mentions ? self::OK : self::MANQUE,
                [] === $mentions ? 'Complètes : la vitrine pourra être publiée.' : \count($mentions).' mention'.(\count($mentions) > 1 ? 's' : '').' à remplir : '.implode(' ; ', $mentions).'.'),
            $this->ligne('mailer', 'Envoi des e-mails configuré', $mailOk ? self::OK : self::MANQUE,
                $mailOk ? 'Un service d’envoi est renseigné (MAILER_DSN).' : 'Aucun service d’envoi n’est renseigné (MAILER_DSN) : aucun e-mail ne peut partir.'),
            $this->ligne('brevo', 'Clé Brevo (SMS)', '' !== trim((string) $this->cleBrevo) ? self::OK : self::MANQUE,
                '' !== trim((string) $this->cleBrevo) ? 'Renseignée.' : 'Absente : aucun SMS ne peut partir.'),
            $this->ligne('mistral', 'Clé Mistral (textes proposés par l’IA)', '' !== trim((string) $this->cleMistral) ? self::OK : self::FACULTATIF,
                '' !== trim((string) $this->cleMistral) ? 'Renseignée.' : 'Absente : les textes s’écrivent à la main.'),
            $this->ligne('tarifs', 'Tarifs des devis', $tarifs > 0 ? self::OK : self::MANQUE,
                $tarifs > 0 ? sprintf('%d tarif%s actif%2$s.', $tarifs, $tarifs > 1 ? 's' : '') : 'Aucun tarif : installez la grille avec app:tarifs:install.'),
            $this->ligne('villes', 'Villes de la zone (score des prospects)', $villes > 0 ? self::OK : self::MANQUE,
                $villes > 0 ? sprintf('%d ville%s.', $villes, $villes > 1 ? 's' : '') : 'Aucune ville : le score ne compte pas la zone.'),
            $this->ligne('modeles', 'Modèles de messages', $modeles > 0 ? self::OK : self::FACULTATIF,
                $modeles > 0 ? sprintf('%d modèle%s.', $modeles, $modeles > 1 ? 's' : '') : 'Aucun modèle : les messages s’écrivent à la main.'),
            $this->ligne('conservation', 'Durée de conservation des prospects', null !== $conservation ? self::OK : self::FACULTATIF,
                null !== $conservation ? sprintf('%d mois.', $conservation) : 'Désactivée : rien n’est effacé automatiquement (à décider).'),
        ];

        $tout = [...$attente, ...$ouvrir];

        return [
            'ouvert' => $publiee && !$simule,
            'en_attente' => $attente,
            'pour_ouvrir' => $ouvrir,
            'resume' => [
                'prets' => \count(array_filter($tout, static fn (array $l): bool => self::OK === $l['etat'])),
                'manquants' => \count(array_filter($tout, static fn (array $l): bool => \in_array($l['etat'], [self::MANQUE, self::ATTENTION], true))),
                'facultatifs' => \count(array_filter($tout, static fn (array $l): bool => self::FACULTATIF === $l['etat'])),
            ],
        ];
    }

    private function nombreAdministrateurs(): int
    {
        $n = 0;
        foreach ($this->em->getRepository(User::class)->findBy(['active' => true]) as $u) {
            if (\in_array('ROLE_ADMIN', $u->getRoles(), true)) {
                ++$n;
            }
        }

        return $n;
    }

    /** @return array{cle: string, libelle: string, etat: string, detail: string} */
    private function ligne(string $cle, string $libelle, string $etat, string $detail): array
    {
        return ['cle' => $cle, 'libelle' => $libelle, 'etat' => $etat, 'detail' => $detail];
    }
}
