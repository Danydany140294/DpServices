<?php

namespace App\Service\Devis;

use App\Entity\CompanySettings;

/**
 * Partie 2 a : coordonnées de l'entreprise attendues sur un devis (Paramètres). Avant un envoi,
 * l'admin est prévenu de ce qui manque ; rien n'est bloqué.
 */
final class CoordonneesDevis
{
    /** @return list<string> libellés des informations manquantes */
    public static function manquantes(CompanySettings $c): array
    {
        $out = [];
        foreach (['nom de l’entreprise' => $c->getName(), 'adresse' => $c->getAddress(), 'SIRET' => $c->getSiret(), 'téléphone' => $c->getPhone(), 'e-mail' => $c->getEmail()] as $libelle => $valeur) {
            if (null === $valeur || '' === trim((string) $valeur)) {
                $out[] = $libelle;
            }
        }

        return $out;
    }

    /**
     * TVA : « Prix HT » seulement si une mention TVA est remplie et ne dit pas « non applicable ».
     * Sans mention, ou « TVA non applicable » : simplement « Prix ».
     */
    public static function tvaApplicable(CompanySettings $c): bool
    {
        $m = mb_strtolower(trim((string) $c->getVatMention()));

        return '' !== $m && !str_contains($m, 'non applicable');
    }
}
