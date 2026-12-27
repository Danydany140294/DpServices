<?php

namespace App\Service\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\Property;
use App\Entity\User;
use App\Service\AccountActivationService;
use App\Service\ActivityLogService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SUITE B6 : devis accepté → propriétaire, en étant guidé.
 *  - Coordonnées et logement pré-remplis depuis le prospect et le devis (adresse, surface), modifiables.
 *  - Aucun doublon : un compte existant avec le même e-mail est repris (s'il est propriétaire), un logement
 *    existant à la même adresse aussi.
 *  - Aucun accès n'est envoyé : le compte est créé sans mot de passe connu, et le lien d'activation part
 *    seulement quand l'administrateur clique « Envoyer le lien » dans Utilisateurs.
 */
final class ConversionClient
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccountActivationService $activation,
        private readonly ActivityLogService $journal,
    ) {
    }

    /** Devis accepté le plus récent, sinon le plus récent tout court. */
    public function devisDeReference(Lead $lead): ?Devis
    {
        $tous = $this->em->getRepository(Devis::class)->findBy(['lead' => $lead]);
        usort($tous, static fn (Devis $a, Devis $b) => ['accepte' === $b->getStatus(), $b->getCreatedAt()] <=> ['accepte' === $a->getStatus(), $a->getCreatedAt()]);

        return $tous[0] ?? null;
    }

    /**
     * Ce qui sera créé ou repris, sans rien enregistrer.
     *
     * @return array{proprietaire: array{prenom: string, nom: string, email: ?string, telephone: ?string}, compte_existant: ?array{id: int, role_proprietaire: bool},
     *     logement: array{nom: string, adresse: ?string, ville: string, surface: ?int}, logement_existant: ?int, devis: ?int, erreurs: list<string>}
     */
    public function apercu(Lead $lead, array $saisie = []): array
    {
        $devis = $this->devisDeReference($lead);
        $parties = explode(' ', trim((string) ($lead->getContactName() ?: $lead->getCompanyName())), 2);
        $email = self::texte($saisie['email'] ?? null) ?? $lead->getEmail();
        $proprio = [
            'prenom' => self::texte($saisie['prenom'] ?? null) ?? $parties[0],
            'nom' => self::texte($saisie['nom'] ?? null) ?? ($parties[1] ?? ''),
            'email' => null !== $email ? mb_strtolower(trim($email)) : null,
            'telephone' => self::texte($saisie['telephone'] ?? null) ?? $lead->getPhone(),
        ];
        $logement = [
            'nom' => self::texte($saisie['logement_nom'] ?? null) ?? 'Logement de '.trim($proprio['prenom'].' '.$proprio['nom']),
            'adresse' => self::texte($saisie['logement_adresse'] ?? null) ?? $devis?->getLogementAdresse(),
            'ville' => self::texte($saisie['logement_ville'] ?? null) ?? (string) $lead->getCity(),
            'surface' => $devis?->getLogementSurface(),
        ];
        $erreurs = [];
        if (null === $proprio['email'] || !filter_var($proprio['email'], FILTER_VALIDATE_EMAIL)) {
            $erreurs[] = 'Une adresse e-mail valide est nécessaire pour créer le compte.';
        }
        if ('' === trim($logement['ville'])) {
            $erreurs[] = 'Indiquez la ville du logement.';
        }
        $compte = null !== $proprio['email'] ? $this->em->getRepository(User::class)->findOneBy(['email' => $proprio['email']]) : null;
        if ($compte instanceof User && !in_array('ROLE_OWNER', $compte->getRoles(), true)) {
            $erreurs[] = 'Un compte qui n\'est pas propriétaire utilise déjà cet e-mail : choisissez-en un autre.';
        }

        return [
            'proprietaire' => $proprio,
            'compte_existant' => $compte instanceof User ? ['id' => (int) $compte->getId(), 'role_proprietaire' => in_array('ROLE_OWNER', $compte->getRoles(), true)] : null,
            'logement' => $logement,
            'logement_existant' => $compte instanceof User ? $this->logementExistant($compte, $logement['adresse'], $logement['nom'])?->getId() : null,
            'devis' => $devis?->getId(),
            'erreurs' => $erreurs,
        ];
    }

    /** @return array{proprietaire: User, logement: Property, cree: bool} */
    public function convertir(Lead $lead, array $saisie = []): array
    {
        $a = $this->apercu($lead, $saisie);
        if ([] !== $a['erreurs']) {
            throw new \DomainException(implode(' ', $a['erreurs']));
        }
        $user = null !== $a['compte_existant'] ? $this->em->find(User::class, $a['compte_existant']['id']) : null;
        $cree = !$user instanceof User;
        if ($cree) {
            $user = (new User())->setEmail((string) $a['proprietaire']['email'])->setRoles(['ROLE_OWNER']);
            $user->setFirstname($a['proprietaire']['prenom']);
            $user->setLastname($a['proprietaire']['nom']);
            $user->setPhone($a['proprietaire']['telephone']);
            // Mot de passe aléatoire que personne ne connaît ; le lien d'activation n'est PAS envoyé ici.
            $this->activation->createToken($user);
            $this->em->persist($user);
        }
        $logement = null !== $a['logement_existant'] ? $this->em->find(Property::class, $a['logement_existant']) : null;
        if (!$logement instanceof Property) {
            $logement = (new Property())->setColor('#039be5')->setName($a['logement']['nom'])->setCity($a['logement']['ville'])->setAddress($a['logement']['adresse'])->setOwner($user);
            $this->em->persist($logement);
        }
        $lead->setStatus('CLIENT')->setNextFollowUp(null)->setNextAction(null);
        $this->em->flush();
        $this->journal->log('Prospect converti en client', sprintf('%s → %s (%s), logement « %s ». Aucun accès envoyé.', $lead->getCompanyName(), $user->getEmail(),
            $cree ? 'compte créé' : 'compte existant repris', $logement->getName()), 'Prospect n° '.$lead->getId());

        return ['proprietaire' => $user, 'logement' => $logement, 'cree' => $cree];
    }

    private function logementExistant(User $owner, ?string $adresse, string $nom): ?Property
    {
        foreach ($owner->getProperties() as $p) {
            if ((null !== $adresse && '' !== trim($adresse) && mb_strtolower(trim((string) $p->getAddress())) === mb_strtolower(trim($adresse)))
                || mb_strtolower(trim((string) $p->getName())) === mb_strtolower(trim($nom))) {
                return $p;
            }
        }

        return null;
    }

    private static function texte(mixed $v): ?string
    {
        return is_string($v) && '' !== trim($v) ? trim($v) : null;
    }
}
