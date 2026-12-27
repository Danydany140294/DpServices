<?php

namespace App\Service\Transfert;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\CompanySettings;
use App\Entity\Property;
use App\Entity\Sector;
use App\Entity\TarifPrestation;
use App\Entity\User;
use App\Entity\Vitrine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Partie 4 B (27/12/2026) : passer SEULEMENT les personnes et logements choisis vers le nouveau site.
 *
 * Export en deux temps : liste() écrit un fichier CSV où le gérant garde les bonnes lignes, puis exporter()
 * écrit un dossier (transfert.json + photos/) à partir de cette liste. Import : planImport() simule,
 * importer() applique tout ou rien. Fichiers toujours HORS du dossier du projet (jamais dans Git).
 *
 * Exporté : propriétaires, leurs logements et photos, agents, réglages (entreprise, vitrine non publiée,
 * secteurs, prestations à planifier, tarifs). JAMAIS : mots de passe, codes d'accès, administrateurs,
 * missions, prospects, devis, notifications, journaux.
 */
final class Transfert
{
    public const FORMAT = 'dpservices-transfert';
    public const VERSION = 1;
    private const MAX_PHOTO = 15 * 1024 * 1024;
    private const TYPES_PHOTO = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projet,
        #[Autowire('%app.property_photos_dir%')]
        private readonly string $photosLogements,
    ) {
    }

    /** Refuse tout chemin situé dans le dossier du projet (Git) : renvoie le chemin absolu propre. */
    public function horsProjet(string $chemin): string
    {
        $chemin = trim($chemin);
        if ('' === $chemin) {
            throw new \InvalidArgumentException('Indiquez un chemin.');
        }
        $parent = realpath(\dirname($chemin));
        if (false === $parent) {
            throw new \InvalidArgumentException(sprintf('Le dossier « %s » n\'existe pas.', \dirname($chemin)));
        }
        $absolu = $parent.\DIRECTORY_SEPARATOR.basename($chemin);
        $norm = static fn (string $p): string => rtrim(strtolower(str_replace('\\', '/', $p)), '/').'/';
        $projet = realpath($this->projet) ?: $this->projet;
        if (str_starts_with($norm($absolu), $norm($projet))) {
            throw new \InvalidArgumentException('Refusé : ce chemin est dans le dossier du projet. Choisissez un dossier hors du projet (par exemple Documents), pour que rien n\'arrive dans Git.');
        }

        return $absolu;
    }

    /**
     * Étape 1 : la liste à relire. Une ligne par propriétaire, logement et agent, plus les réglages.
     *
     * @return int nombre de lignes
     */
    public function ecrireListe(string $fichier): int
    {
        $fichier = $this->horsProjet($fichier);
        $f = fopen($fichier, 'x');
        if (false === $f) {
            throw new \InvalidArgumentException('Impossible de créer ce fichier (il existe peut-être déjà).');
        }
        fwrite($f, "\u{FEFF}");
        fputcsv($f, ['garder', 'type', 'id', 'nom', 'detail'], ';', '"', '');
        $n = 0;
        fputcsv($f, ['oui', 'reglages', '0', 'Réglages', 'entreprise, vitrine (non publiée), secteurs, prestations, tarifs'], ';', '"', '');
        ++$n;
        $users = $this->em->getRepository(User::class)->findBy([], ['lastname' => 'ASC', 'firstname' => 'ASC']);
        foreach ($users as $u) {
            if (!\in_array('ROLE_OWNER', $u->getRoles(), true)) {
                continue;
            }
            fputcsv($f, ['oui', 'proprietaire', (string) $u->getId(), trim($u->getFirstname().' '.$u->getLastname()), (string) $u->getEmail()], ';', '"', '');
            ++$n;
            foreach ($this->em->getRepository(Property::class)->findBy(['owner' => $u], ['name' => 'ASC']) as $p) {
                fputcsv($f, ['oui', 'logement', (string) $p->getId(), (string) $p->getName(), 'de '.$u->getEmail().' — '.$p->getCity()], ';', '"', '');
                ++$n;
            }
        }
        foreach ($users as $u) {
            if (\in_array('ROLE_CLEANER', $u->getRoles(), true) && !\in_array('ROLE_ADMIN', $u->getRoles(), true)) {
                fputcsv($f, ['oui', 'agent', (string) $u->getId(), trim($u->getFirstname().' '.$u->getLastname()), (string) $u->getEmail()], ';', '"', '');
                ++$n;
            }
        }
        fclose($f);

        return $n;
    }

    /**
     * Étape 2 : le dossier d'export, à partir de la liste relue (seules les lignes « oui »).
     *
     * @return array{personnes: int, logements: int, photos: int, codes: int}
     */
    public function exporter(string $liste, string $dossier): array
    {
        $choix = $this->lireListe($this->horsProjet($liste));
        $dossier = $this->horsProjet($dossier);
        if (file_exists($dossier)) {
            throw new \InvalidArgumentException('Ce dossier existe déjà : indiquez un nouveau dossier, il sera créé.');
        }

        $personnes = [];
        $logements = [];
        $photos = [];
        $codes = 0;
        foreach (['proprietaire' => 'ROLE_OWNER', 'agent' => 'ROLE_CLEANER'] as $type => $role) {
            foreach ($choix[$type] as $id) {
                $u = $this->em->find(User::class, $id);
                if (!$u instanceof User || !\in_array($role, $u->getRoles(), true) || \in_array('ROLE_ADMIN', $u->getRoles(), true)) {
                    throw new \InvalidArgumentException(sprintf('Ligne %s n° %d : personne introuvable ou rôle différent. Refaites la liste.', $type, $id));
                }
                $personnes[] = ['email' => $u->getEmail(), 'prenom' => $u->getFirstname(), 'nom' => $u->getLastname(), 'telephone' => $u->getPhone(),
                    'role' => $role, 'secteur' => $u->getSector(), 'actif' => $u->isActive()];
            }
        }
        foreach ($choix['logement'] as $id) {
            $p = $this->em->find(Property::class, $id);
            if (!$p instanceof Property) {
                throw new \InvalidArgumentException(sprintf('Ligne logement n° %d : logement introuvable. Refaites la liste.', $id));
            }
            if (!\in_array($p->getOwner()?->getId(), $choix['proprietaire'], true)) {
                throw new \InvalidArgumentException(sprintf('Le logement « %s » est gardé mais pas son propriétaire : gardez les deux, ou aucun.', $p->getName()));
            }
            $photo = null;
            $source = null !== $p->getPhoto() ? $this->photosLogements.'/'.basename($p->getPhoto()) : null;
            if (null !== $source && is_file($source)) {
                $photo = sprintf('logement-%d.%s', \count($logements) + 1, pathinfo($source, \PATHINFO_EXTENSION) ?: 'jpg');
                $photos[$photo] = $source;
            }
            $aCodes = null !== $p->getAccessCodesEncrypted() && '' !== $p->getAccessCodesEncrypted();
            $codes += (int) $aCodes;
            $logements[] = ['proprietaire' => $p->getOwner()->getEmail(), 'nom' => $p->getName(), 'ville' => $p->getCity(), 'adresse' => $p->getAddress(),
                'secteur' => $p->getSector(), 'couleur' => $p->getColor(), 'instructions' => $p->getInstructions(), 'checklist' => $p->getChecklistExtra(),
                'equipements' => $p->getEquipment(), 'photo' => $photo, 'codes_a_ressaisir' => $aCodes];
        }

        $data = ['format' => self::FORMAT, 'version' => self::VERSION, 'cree_le' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'reglages' => $choix['reglages'] ? $this->reglages() : null, 'personnes' => $personnes, 'logements' => $logements];

        if (!@mkdir($dossier.'/photos', 0o700, true)) {
            throw new \RuntimeException('Impossible de créer le dossier d\'export.');
        }
        foreach ($photos as $nom => $source) {
            copy($source, $dossier.'/photos/'.$nom);
        }
        file_put_contents($dossier.'/transfert.json', json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

        return ['personnes' => \count($personnes), 'logements' => \count($logements), 'photos' => \count($photos), 'codes' => $codes];
    }

    /**
     * Simulation de l'import : lit et vérifie tout, n'écrit rien.
     *
     * @return array{lignes: list<array{action: string, quoi: string, detail: string}>, recap: array<string, list<string>>, codes: list<string>, data: array<string, mixed>}
     */
    public function planImport(string $dossier): array
    {
        $dossier = $this->horsProjet($dossier);
        $data = $this->lireExport($dossier);
        $missions = $this->em->getRepository(CleaningRequest::class)->count([]);
        if ($missions > 0) {
            throw new \InvalidArgumentException(sprintf('Refusé : cette base contient déjà %d mission(s). L\'import se fait sur un site neuf, avant toute mission.', $missions));
        }

        $lignes = [];
        $recap = [];
        $codes = [];
        $users = $this->em->getRepository(User::class);
        if (null !== $data['reglages']) {
            $r = $data['reglages'];
            $existe = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
            $lignes[] = null === $existe || '' === trim((string) $existe->getName())
                ? ['action' => 'créer', 'quoi' => 'Réglages de l\'entreprise', 'detail' => (string) ($r['societe']['nom'] ?? '')]
                : ['action' => 'garder', 'quoi' => 'Réglages de l\'entreprise', 'detail' => 'déjà réglés sur ce site : inchangés'];
            $lignes[] = null === $this->em->find(Vitrine::class, Vitrine::SINGLE_ID)
                ? ['action' => 'créer', 'quoi' => 'Vitrine', 'detail' => 'non publiée : à relire avant de publier']
                : ['action' => 'garder', 'quoi' => 'Vitrine', 'detail' => 'déjà présente : inchangée'];
            foreach ($r['secteurs'] as $s) {
                $lignes[] = ['action' => $this->em->getRepository(Sector::class)->findOneBy(['name' => $s['nom']]) ? 'garder' : 'créer', 'quoi' => 'Secteur '.$s['nom'], 'detail' => $s['fuseau']];
            }
            foreach ($r['prestations'] as $s) {
                $lignes[] = ['action' => $this->em->getRepository(CleaningService::class)->findOneBy(['name' => $s['nom']]) ? 'garder' : 'créer', 'quoi' => 'Prestation '.$s['nom'], 'detail' => $s['duree_a_fixer'] ? 'durée fixée en planifiant' : $s['duree'].' min'];
            }
            $nbTarifs = 0;
            foreach ($r['tarifs'] as $t) {
                $nbTarifs += null === $this->tarifExistant($t) ? 1 : 0;
            }
            $lignes[] = ['action' => $nbTarifs > 0 ? 'créer' : 'garder', 'quoi' => 'Tarifs des devis', 'detail' => sprintf('%d nouveau(x) sur %d', $nbTarifs, \count($r['tarifs']))];
        }
        foreach ($data['personnes'] as $p) {
            $existe = $users->findOneBy(['email' => $p['email']]);
            if (null !== $existe && !\in_array($p['role'], $existe->getRoles(), true)) {
                throw new \InvalidArgumentException(sprintf('Refusé : %s existe déjà sur ce site avec un autre rôle.', $p['email']));
            }
            $lignes[] = ['action' => null === $existe ? 'créer' : 'garder', 'quoi' => ('ROLE_OWNER' === $p['role'] ? 'Propriétaire ' : 'Agent ').$p['email'], 'detail' => trim($p['prenom'].' '.$p['nom']).(null === $existe ? ' — lien d\'activation à envoyer' : ' — déjà présent')];
            if ('ROLE_OWNER' === $p['role']) {
                $recap[$p['email']] = [];
            }
        }
        foreach ($data['logements'] as $l) {
            if (!\array_key_exists($l['proprietaire'], $recap)) {
                throw new \InvalidArgumentException(sprintf('Le logement « %s » appartient à %s, absent du fichier.', $l['nom'], $l['proprietaire']));
            }
            $owner = $users->findOneBy(['email' => $l['proprietaire']]);
            $existe = null !== $owner && null !== $this->em->getRepository(Property::class)->findOneBy(['owner' => $owner, 'name' => $l['nom']]);
            $lignes[] = ['action' => $existe ? 'garder' : 'créer', 'quoi' => 'Logement '.$l['nom'], 'detail' => $l['proprietaire'].(null !== $l['photo'] ? ', avec photo' : '').($existe ? ' — déjà présent' : '')];
            $recap[$l['proprietaire']][] = $l['nom'].' ('.$l['ville'].')';
            if ($l['codes_a_ressaisir']) {
                $codes[] = $l['nom'].' — '.$l['proprietaire'];
            }
        }

        return ['lignes' => $lignes, 'recap' => $recap, 'codes' => $codes, 'data' => $data];
    }

    /**
     * Applique l'import, tout ou rien. Relançable : ce qui existe déjà est gardé tel quel, jamais en double.
     *
     * @return array{crees: int}
     */
    public function importer(string $dossier): array
    {
        $plan = $this->planImport($dossier);
        $data = $plan['data'];
        $dossier = $this->horsProjet($dossier);
        $copiees = [];
        $crees = 0;
        try {
            $this->em->wrapInTransaction(function () use ($data, $dossier, &$copiees, &$crees): void {
                if (null !== $data['reglages']) {
                    $crees += $this->importerReglages($data['reglages']);
                }
                $users = $this->em->getRepository(User::class);
                $parEmail = [];
                foreach ($data['personnes'] as $p) {
                    $u = $users->findOneBy(['email' => $p['email']]);
                    if (null === $u) {
                        // Aucun mot de passe connu : la personne choisit le sien avec le lien d'activation.
                        $u = (new User())->setEmail($p['email'])->setFirstname($p['prenom'])->setLastname($p['nom'])->setPhone($p['telephone'])
                            ->setRoles([$p['role']])->setSector($p['secteur'])->setActive((bool) $p['actif']);
                        $u->setPassword('!'.bin2hex(random_bytes(32)));
                        $this->valider($u, 'personne '.$p['email']);
                        $this->em->persist($u);
                        ++$crees;
                    }
                    $parEmail[$p['email']] = $u;
                }
                $this->em->flush();
                foreach ($data['logements'] as $l) {
                    $owner = $parEmail[$l['proprietaire']];
                    if (null !== $owner->getId() && null !== $this->em->getRepository(Property::class)->findOneBy(['owner' => $owner, 'name' => $l['nom']])) {
                        continue;
                    }
                    $p = (new Property())->setName($l['nom'])->setCity((string) $l['ville'])->setAddress($l['adresse'])->setSector($l['secteur'])
                        ->setColor((string) ($l['couleur'] ?? '#039be5'))->setInstructions($l['instructions'])->setChecklistExtra($l['checklist'])->setEquipment($l['equipements'])->setOwner($owner);
                    if (null !== $l['photo']) {
                        $p->setPhoto($copiees[] = $this->copierPhoto($dossier.'/photos/'.$l['photo']));
                    }
                    $this->valider($p, 'logement '.$l['nom']);
                    $this->em->persist($p);
                    ++$crees;
                }
                $this->em->flush();
            });
        } catch (\Throwable $e) {
            foreach ($copiees as $nom) {
                @unlink($this->photosLogements.'/'.$nom);
            }
            throw $e;
        }

        return ['crees' => $crees];
    }

    /** @return array<string, mixed> */
    private function reglages(): array
    {
        $s = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        $v = $this->em->find(Vitrine::class, Vitrine::SINGLE_ID);

        return [
            'societe' => null === $s ? null : ['nom' => $s->getName(), 'telephone' => $s->getPhone(), 'email' => $s->getEmail(), 'adresse' => $s->getAddress(),
                'siret' => $s->getSiret(), 'accroche' => $s->getTagline(), 'tva' => $s->getVatMention(), 'validite_devis' => $s->getQuoteValidityDays(),
                'signature' => $s->getEmailSignature(), 'temps_trajet' => $s->getTempsTrajetMinutes()],
            'vitrine' => null === $v ? null : ['titre' => $v->getTitre(), 'accroche' => $v->getAccroche(), 'prestations' => $v->getPrestations(),
                'zone_codes' => $v->getZoneCodesPostaux(), 'zone_texte' => $v->getZoneTexte(), 'horaires' => $v->getHoraires(), 'delai' => $v->getDelaiReponse(), 'pourquoi' => $v->getPourquoi(),
                'editeur' => $v->getEditeur(), 'forme_capital' => $v->getFormeCapital(), 'rcs' => $v->getRcs(), 'directeur' => $v->getDirecteurPublication(),
                'hebergeur_nom' => $v->getHebergeurNom(), 'hebergeur_adresse' => $v->getHebergeurAdresse(), 'hebergeur_telephone' => $v->getHebergeurTelephone()],
            'secteurs' => array_map(fn (Sector $x) => ['nom' => $x->getName(), 'fuseau' => $x->getTimezone()], $this->em->getRepository(Sector::class)->findAll()),
            'prestations' => array_map(fn (CleaningService $x) => ['nom' => $x->getName(), 'duree' => $x->getDuration(), 'duree_a_fixer' => $x->isDureeAFixer(), 'checklist' => $x->getChecklistTemplate()], $this->em->getRepository(CleaningService::class)->findAll()),
            'tarifs' => array_map(fn (TarifPrestation $x) => ['code' => $x->getCode(), 'nom' => $x->getNom(), 'categorie' => $x->getCategorie(), 'prix' => $x->getPrix(), 'unite' => $x->getUnite(),
                'surface_min' => $x->getSurfaceMin(), 'surface_max' => $x->getSurfaceMax(), 'sur_devis' => $x->isSurDevis(), 'description' => $x->getDescription(), 'actif' => $x->isActif()], $this->em->getRepository(TarifPrestation::class)->findAll()),
        ];
    }

    /** @param array<string, mixed> $r */
    private function importerReglages(array $r): int
    {
        $n = 0;
        $s = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        if (null !== $r['societe'] && (null === $s || '' === trim((string) $s->getName()))) {
            $s ??= new CompanySettings();
            $x = $r['societe'];
            $s->setName($x['nom'])->setPhone($x['telephone'])->setEmail($x['email'])->setAddress($x['adresse'])->setSiret($x['siret'])->setTagline($x['accroche'])
                ->setVatMention($x['tva'])->setQuoteValidityDays($x['validite_devis'])->setEmailSignature($x['signature'])->setTempsTrajetMinutes($x['temps_trajet']);
            $this->em->persist($s);
            ++$n;
        }
        if (null !== $r['vitrine'] && null === $this->em->find(Vitrine::class, Vitrine::SINGLE_ID)) {
            $x = $r['vitrine'];
            $v = (new Vitrine())->setTitre($x['titre'])->setAccroche($x['accroche'])->setPrestations($x['prestations'])->setZoneCodesPostaux($x['zone_codes'])
                ->setZoneTexte($x['zone_texte'])->setHoraires($x['horaires'])->setDelaiReponse($x['delai'])->setPourquoi(\is_array($x['pourquoi'] ?? null) ? $x['pourquoi'] : [])->setEditeur($x['editeur'])->setFormeCapital($x['forme_capital'])
                ->setRcs($x['rcs'])->setDirecteurPublication($x['directeur'])->setHebergeurNom($x['hebergeur_nom'])->setHebergeurAdresse($x['hebergeur_adresse'])
                ->setHebergeurTelephone($x['hebergeur_telephone'])->setPubliee(false);
            $this->em->persist($v);
            ++$n;
        }
        foreach ($r['secteurs'] as $x) {
            if (null === $this->em->getRepository(Sector::class)->findOneBy(['name' => $x['nom']])) {
                $sec = new Sector($x['nom'], $x['fuseau']);
                $this->valider($sec, 'secteur '.$x['nom']);
                $this->em->persist($sec);
                ++$n;
            }
        }
        foreach ($r['prestations'] as $x) {
            if (null === $this->em->getRepository(CleaningService::class)->findOneBy(['name' => $x['nom']])) {
                $this->em->persist((new CleaningService())->setName($x['nom'])->setDuration((int) $x['duree'])->setDureeAFixer((bool) $x['duree_a_fixer'])->setChecklistTemplate($x['checklist']));
                ++$n;
            }
        }
        foreach ($r['tarifs'] as $x) {
            if (null === $this->tarifExistant($x)) {
                $this->em->persist((new TarifPrestation())->setCode($x['code'])->setNom($x['nom'])->setCategorie($x['categorie'])->setPrix((float) $x['prix'])->setUnite($x['unite'])
                    ->setSurfaceMin($x['surface_min'])->setSurfaceMax($x['surface_max'])->setSurDevis((bool) $x['sur_devis'])->setDescription($x['description'])->setActif((bool) $x['actif']));
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }

    /** @param array<string, mixed> $t */
    private function tarifExistant(array $t): ?TarifPrestation
    {
        $repo = $this->em->getRepository(TarifPrestation::class);

        return (null !== $t['code'] ? $repo->findOneBy(['code' => $t['code']]) : null) ?? $repo->findOneBy(['nom' => $t['nom']]);
    }

    private function valider(object $o, string $quoi): void
    {
        $erreurs = $this->validator->validate($o);
        if (\count($erreurs) > 0) {
            throw new \InvalidArgumentException(sprintf('Refusé (%s) : %s', $quoi, $erreurs[0]->getMessage()));
        }
    }

    private function copierPhoto(string $source): string
    {
        $type = is_file($source) && filesize($source) <= self::MAX_PHOTO ? (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($source) : '';
        $ext = self::TYPES_PHOTO[$type] ?? null;
        if (null === $ext || false === @getimagesize($source)) {
            throw new \InvalidArgumentException(sprintf('Photo refusée : %s (JPEG, PNG ou WebP de 15 Mo au plus).', basename($source)));
        }
        if (!is_dir($this->photosLogements) && !@mkdir($this->photosLogements, 0o770, true) && !is_dir($this->photosLogements)) {
            throw new \RuntimeException('Dossier des photos indisponible.');
        }
        $nom = bin2hex(random_bytes(16)).'.'.$ext;
        if (!copy($source, $this->photosLogements.'/'.$nom)) {
            throw new \RuntimeException('Photo non copiée : '.basename($source));
        }

        return $nom;
    }

    /** @return array{reglages: bool, proprietaire: list<int>, logement: list<int>, agent: list<int>} */
    private function lireListe(string $fichier): array
    {
        $f = is_file($fichier) ? fopen($fichier, 'r') : false;
        if (false === $f) {
            throw new \InvalidArgumentException('Liste introuvable : lancez d\'abord l\'étape 1 (--liste).');
        }
        $choix = ['reglages' => false, 'proprietaire' => [], 'logement' => [], 'agent' => []];
        fgetcsv($f, null, ';', '"', '');
        while (false !== ($l = fgetcsv($f, null, ';', '"', ''))) {
            $garder = strtolower(trim((string) preg_replace('/^\x{FEFF}/u', '', (string) ($l[0] ?? ''))));
            $type = trim((string) ($l[1] ?? ''));
            if (!\in_array($garder, ['oui', 'o', 'x', '1'], true)) {
                continue;
            }
            if ('reglages' === $type) {
                $choix['reglages'] = true;
            } elseif (isset($choix[$type]) && ctype_digit(trim((string) ($l[2] ?? '')))) {
                $choix[$type][] = (int) $l[2];
            }
        }
        fclose($f);

        return $choix;
    }

    /** @return array<string, mixed> */
    private function lireExport(string $dossier): array
    {
        $json = is_file($dossier.'/transfert.json') ? file_get_contents($dossier.'/transfert.json') : false;
        if (false === $json) {
            throw new \InvalidArgumentException('Dossier d\'export introuvable (transfert.json absent).');
        }
        try {
            $data = json_decode($json, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Fichier transfert.json illisible.');
        }
        if (!\is_array($data) || self::FORMAT !== ($data['format'] ?? null) || self::VERSION !== ($data['version'] ?? null)) {
            throw new \InvalidArgumentException('Ce dossier ne vient pas de app:transfert:exporter (ou d\'une autre version).');
        }
        foreach ($data['personnes'] ?? [] as $p) {
            if (!\in_array($p['role'] ?? null, ['ROLE_OWNER', 'ROLE_CLEANER'], true) || !filter_var($p['email'] ?? '', \FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Fichier refusé : seuls des propriétaires et agents avec un e-mail valide sont importés.');
            }
        }
        foreach ($data['logements'] ?? [] as $l) {
            if (null !== ($l['photo'] ?? null) && basename((string) $l['photo']) !== $l['photo']) {
                throw new \InvalidArgumentException('Fichier refusé : nom de photo invalide.');
            }
        }

        return ['reglages' => $data['reglages'] ?? null, 'personnes' => $data['personnes'] ?? [], 'logements' => $data['logements'] ?? []];
    }
}
