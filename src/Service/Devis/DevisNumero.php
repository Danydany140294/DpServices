<?php

namespace App\Service\Devis;

use App\Entity\Devis;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Partie 2 a (28/12/2026) : numéro de devis du type DEV-2026-001, suivi par année, jamais deux fois le même.
 * Un verrou PostgreSQL (le temps de la transaction) empêche deux créations simultanées de prendre le
 * même numéro ; l'index unique de la base reste la dernière garantie. Les devis faits avant cette
 * partie n'ont pas de numéro : ils gardent l'affichage « N° 12 » qu'ils avaient (rien n'est renuméroté).
 */
final class DevisNumero
{
    private const VERROU = 2026122801;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** À appeler dans la transaction qui enregistre le devis. */
    public function attribuer(Devis $devis): string
    {
        $db = $this->em->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('Le numéro de devis s\'attribue dans une transaction.');
        }
        $db->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::VERROU]);
        $annee = ($devis->getCreatedAt() ?? new \DateTimeImmutable())->format('Y');
        $prefixe = 'DEV-'.$annee.'-';
        // Position écrite en nombre dans la requête (un paramètre texte ferait de SUBSTRING une recherche par motif).
        $debut = \strlen($prefixe) + 1;
        $max = (int) $db->fetchOne(
            sprintf("SELECT COALESCE(MAX(CAST(SUBSTRING(numero FROM %d) AS INTEGER)), 0) FROM devis WHERE numero LIKE ? AND SUBSTRING(numero FROM %d) ~ '^[0-9]+$'", $debut, $debut),
            [$prefixe.'%'],
        );
        $numero = $prefixe.str_pad((string) ($max + 1), 3, '0', \STR_PAD_LEFT);
        $devis->setNumero($numero);

        return $numero;
    }
}
