<?php

namespace App\Service\Acquisition;

use App\Entity\Lead;
use Doctrine\ORM\EntityManagerInterface;

use function Symfony\Component\String\u;

/**
 * SUITE B4 : repérage des doublons d'un prospect, par e-mail, téléphone, site web et nom proche.
 * Sert à la création, à la recherche et à l'import. Une seule requête légère (id et 5 colonnes) :
 * 2 000 prospects se comparent en mémoire sans charger les entités.
 *
 * « Sûr » : même e-mail, même téléphone, même site ou même nom une fois nettoyé.
 * « Possible » : nom proche (une ou deux lettres de différence), à vérifier à la main.
 */
final class Doublons
{
    public const SUR = 'sur';
    public const POSSIBLE = 'possible';

    /** Mots qui ne distinguent pas deux entreprises. */
    private const MOTS_VIDES = ['sarl', 'sas', 'sasu', 'eurl', 'sa', 'sci', 'ei', 'la', 'le', 'les', 'l', 'de', 'du', 'des', 'd', 'et', 'the'];

    /** @var list<array{id: int, nom: string, cle: string, email: ?string, tel: ?string, site: ?string, statut: string}>|null */
    private ?array $index = null;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param array{nom?: ?string, email?: ?string, telephone?: ?string, site?: ?string} $donnees
     *
     * @return list<array{id: int, nom: string, statut: string, niveau: string, raisons: list<string>}>
     */
    public function chercher(array $donnees, ?int $saufId = null): array
    {
        $cle = self::cleNom((string) ($donnees['nom'] ?? ''));
        $email = self::email($donnees['email'] ?? null);
        $tel = self::telephone($donnees['telephone'] ?? null);
        $site = self::site($donnees['site'] ?? null);
        $trouves = [];
        foreach ($this->index() as $l) {
            if ($l['id'] === $saufId) {
                continue;
            }
            $raisons = [];
            if (null !== $email && $email === $l['email']) {
                $raisons[] = 'même e-mail';
            }
            if (null !== $tel && $tel === $l['tel']) {
                $raisons[] = 'même téléphone';
            }
            if (null !== $site && $site === $l['site']) {
                $raisons[] = 'même site web';
            }
            if ('' !== $cle && $cle === $l['cle']) {
                $raisons[] = 'même nom';
            }
            $niveau = self::SUR;
            if ([] === $raisons && self::nomProche($cle, $l['cle'])) {
                $raisons[] = 'nom proche';
                $niveau = self::POSSIBLE;
            }
            if ([] !== $raisons) {
                $trouves[] = ['id' => $l['id'], 'nom' => $l['nom'], 'statut' => $l['statut'], 'niveau' => $niveau, 'raisons' => $raisons];
            }
        }
        usort($trouves, static fn ($a, $b) => [self::SUR !== $a['niveau'], -count($a['raisons'])] <=> [self::SUR !== $b['niveau'], -count($b['raisons'])]);

        return $trouves;
    }

    /** @return list<array{id: int, nom: string, statut: string, niveau: string, raisons: list<string>}> */
    public function pourLead(Lead $lead): array
    {
        return $this->chercher(['nom' => $lead->getCompanyName(), 'email' => $lead->getEmail(), 'telephone' => $lead->getPhone(), 'site' => $lead->getWebsite()], $lead->getId());
    }

    /** Après une création ou un import, l'index est relu. */
    public function oublier(): void
    {
        $this->index = null;
    }

    public static function cleNom(string $nom): string
    {
        $mots = preg_split('/[^a-z0-9]+/', u($nom)->ascii()->lower()->toString(), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_values(array_diff($mots, self::MOTS_VIDES)));
    }

    public static function nomProche(string $a, string $b): bool
    {
        if ('' === $a || '' === $b || $a === $b || min(strlen($a), strlen($b)) < 6) {
            return false;
        }
        $ecart = levenshtein($a, $b);

        return $ecart <= (min(strlen($a), strlen($b)) >= 12 ? 2 : 1);
    }

    public static function email(?string $email): ?string
    {
        $e = mb_strtolower(trim((string) $email));

        return '' === $e ? null : $e;
    }

    /** Chiffres seuls ; +33 6… et 06… donnent la même clé (9 derniers chiffres). */
    public static function telephone(?string $tel): ?string
    {
        $c = preg_replace('/\D+/', '', (string) $tel) ?? '';

        return strlen($c) < 9 ? null : substr($c, -9);
    }

    /** Domaine seul, sans « www. » ni « https:// » ni chemin. */
    public static function site(?string $site): ?string
    {
        $s = mb_strtolower(trim((string) $site));
        if ('' === $s) {
            return null;
        }
        $hote = parse_url(str_contains($s, '://') ? $s : 'http://'.$s, PHP_URL_HOST);
        $hote = is_string($hote) ? preg_replace('/^www\./', '', $hote) : null;

        return '' === $hote ? null : $hote;
    }

    /** @return list<array{id: int, nom: string, cle: string, email: ?string, tel: ?string, site: ?string, statut: string}> */
    private function index(): array
    {
        if (null !== $this->index) {
            return $this->index;
        }
        $this->index = [];
        foreach ($this->em->createQuery('SELECT l.id, l.companyName, l.email, l.phone, l.website, l.status FROM '.Lead::class.' l')->toIterable() as $r) {
            $this->index[] = ['id' => (int) $r['id'], 'nom' => (string) $r['companyName'], 'cle' => self::cleNom((string) $r['companyName']),
                'email' => self::email($r['email']), 'tel' => self::telephone($r['phone']), 'site' => self::site($r['website']), 'statut' => (string) $r['status']];
        }

        return $this->index;
    }
}
