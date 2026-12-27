<?php

namespace App\Service\Site;

use App\Entity\CompanySettings;
use App\Entity\Vitrine;
use App\Service\Company\CompanySettingsProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * LOT 8 : lit les réglages de la vitrine et dit ce qui manque pour la publier.
 * Publier sans les mentions légales obligatoires est impossible (le serveur refuse).
 */
final class VitrineProvider implements ResetInterface
{
    private ?Vitrine $cached = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanySettingsProvider $company,
    ) {
    }

    public function get(): Vitrine
    {
        return $this->cached ??= $this->em->find(Vitrine::class, Vitrine::SINGLE_ID) ?? new Vitrine();
    }

    /** Entre deux requêtes d'un même processus, la copie gardée est oubliée puis relue (comme en production). */
    public function reset(): void
    {
        $this->cached = null;
    }

    public function entreprise(): CompanySettings
    {
        return $this->company->get();
    }

    public function save(Vitrine $v): void
    {
        $v->setUpdatedAt(new \DateTimeImmutable());
        if (!$this->em->contains($v)) {
            $this->em->persist($v);
        }
        $this->em->flush();
        $this->cached = $v;
    }

    /** Visible des visiteurs : cochée ET mentions complètes (contrôle refait à chaque affichage). */
    public function estPubliee(): bool
    {
        $v = $this->get();

        return $v->isPubliee() && [] === $this->mentionsManquantes($v);
    }

    /**
     * Mentions légales obligatoires encore vides (article 6 de la loi pour la confiance dans l'économie numérique).
     * La forme juridique et le capital ne sont demandés que pour une société : facultatifs ici.
     *
     * @return list<string> libellés, dans l'ordre de la page Paramètres
     */
    public function mentionsManquantes(Vitrine $v): array
    {
        $c = $this->company->get();
        $manque = [];
        foreach ([
            'Nom ou raison sociale de l’éditeur (Vitrine)' => $v->getEditeur(),
            'Adresse (Entreprise)' => $c->getAddress(),
            'Téléphone (Entreprise)' => $c->getPhone(),
            'E-mail (Entreprise)' => $c->getEmail(),
            'SIRET (Entreprise)' => $c->getSiret(),
            'Directeur de la publication (Vitrine)' => $v->getDirecteurPublication(),
            'Nom de l’hébergeur (Vitrine)' => $v->getHebergeurNom(),
            'Adresse de l’hébergeur (Vitrine)' => $v->getHebergeurAdresse(),
            'Téléphone de l’hébergeur (Vitrine)' => $v->getHebergeurTelephone(),
        ] as $libelle => $valeur) {
            if (null === $valeur || '' === trim($valeur)) {
                $manque[] = $libelle;
            }
        }

        return $manque;
    }

    /**
     * Code postal du visiteur comparé à la zone. Zone vide : null (on ne vérifie pas, le formulaire s'affiche).
     */
    public function couvre(string $codePostal): ?bool
    {
        $codes = $this->get()->getZoneCodes();
        if ([] === $codes) {
            return null;
        }
        foreach ($codes as $debut) {
            if (str_starts_with($codePostal, $debut)) {
                return true;
            }
        }

        return false;
    }
}
