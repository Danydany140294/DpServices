<?php

namespace App\Service\Acquisition;

use App\Entity\Lead;
use App\Service\Company\CompanySettingsProvider;

/**
 * SUITE B7 : variables des modèles d'e-mail et de SMS, aperçu réel sur un prospect et compte des caractères.
 * Une variable inconnue ou vide est signalée : l'envoi est alors refusé (contrôle aussi dans ProspectionSender).
 * Les textes proposés par l'IA restent des brouillons : alertes() signale chiffres, promesses et avis à vérifier.
 */
final class ModelesMessages
{
    /** Variable => explication en français. */
    public const VARIABLES = [
        'prenom' => 'Prénom du contact',
        'contact' => 'Nom complet du contact',
        'entreprise' => 'Nom de l’entreprise du prospect',
        'ville' => 'Ville du prospect',
        'mon_entreprise' => 'Nom de votre entreprise (Paramètres)',
        'mon_telephone' => 'Votre téléphone (Paramètres)',
        'signature' => 'Votre signature d’e-mail (Paramètres)',
    ];

    /** Consigne ajoutée à chaque demande de texte à l'IA : le texte reste un brouillon relu avant envoi. */
    public const REGLES_IA = 'N’invente aucun chiffre, aucun avis, aucune note, aucun client, aucune promesse ni garantie (délai, prix, résultat). Écris un brouillon sobre que je relirai avant tout envoi.';

    /** Longueur d'un SMS sans accent (GSM 7 bits), et avec un caractère hors de cet alphabet (Unicode). */
    public const SMS_GSM = 160;
    public const SMS_UNICODE = 70;

    public function __construct(private readonly CompanySettingsProvider $company)
    {
    }

    /**
     * @return array{objet: ?string, corps: string, manquantes: list<string>, inconnues: list<string>, caracteres: int, sms: int, alertes: list<string>}
     */
    public function rendre(?string $objet, string $corps, Lead $lead): array
    {
        $valeurs = $this->valeurs($lead);
        $manquantes = [];
        $inconnues = [];
        $remplacer = static function (string $texte) use ($valeurs, &$manquantes, &$inconnues): string {
            return (string) preg_replace_callback('/\{\s*([a-z_]+)\s*\}/i', static function (array $m) use ($valeurs, &$manquantes, &$inconnues): string {
                $nom = mb_strtolower($m[1]);
                if (!array_key_exists($nom, $valeurs)) {
                    $inconnues[] = '{'.$nom.'}';

                    return $m[0];
                }
                if (null === $valeurs[$nom] || '' === trim($valeurs[$nom])) {
                    $manquantes[] = '{'.$nom.'}';

                    return $m[0];
                }

                return $valeurs[$nom];
            }, $texte);
        };
        $objetRendu = null !== $objet ? $remplacer($objet) : null;
        $corpsRendu = $remplacer($corps);

        return [
            'objet' => $objetRendu,
            'corps' => $corpsRendu,
            'manquantes' => array_values(array_unique($manquantes)),
            'inconnues' => array_values(array_unique($inconnues)),
            'caracteres' => mb_strlen($corpsRendu),
            'sms' => self::nombreSms($corpsRendu),
            'alertes' => self::alertes(($objetRendu ?? '').' '.$corpsRendu),
        ];
    }

    /** Variables restées entre accolades dans un texte déjà rempli (contrôle avant tout envoi). */
    public static function restes(string $texte): array
    {
        preg_match_all('/\{\s*[a-z_]+\s*\}/i', $texte, $m);

        return array_values(array_unique($m[0]));
    }

    public static function nombreSms(string $texte): int
    {
        if ('' === $texte) {
            return 0;
        }
        $unicode = 1 === preg_match('/[^\x{0A}\x{0D}\x{20}-\x{7E}£¥èéùìòÇØøÅåÄÖÑÜ§äöñüàÉ€]/u', $texte);
        $n = mb_strlen($texte);
        $seul = $unicode ? self::SMS_UNICODE : self::SMS_GSM;
        $partie = $unicode ? 67 : 153;

        return $n <= $seul ? 1 : (int) ceil($n / $partie);
    }

    /**
     * Ce qu'il faut relire dans un brouillon (surtout s'il vient de l'IA) : chiffres, promesses, avis.
     *
     * @return list<string>
     */
    public static function alertes(string $texte): array
    {
        $a = [];
        if (1 === preg_match('/\d+\s*(%|€|euros?|clients?|logements?|ans|avis|étoiles?)/iu', $texte)) {
            $a[] = 'Un chiffre est cité : vérifiez qu’il est exact.';
        }
        if (1 === preg_match('/garanti|promet|sans faute|toujours parfait|100\s*%|meilleur/iu', $texte)) {
            $a[] = 'Une promesse ou une garantie est écrite : retirez-la si elle n’est pas tenue.';
        }
        if (1 === preg_match('/avis|témoignage|note de|étoiles?|recommandé par/iu', $texte)) {
            $a[] = 'Un avis ou une note est cité : n’en écrivez aucun qui ne soit réel.';
        }

        return $a;
    }

    /**
     * Q6 : valeurs des variables pour ce prospect, pour l'aperçu en direct de l'écran « Écrire un message ».
     *
     * @return array<string, ?string>
     */
    public function valeursPour(Lead $lead): array
    {
        return $this->valeurs($lead);
    }

    /** @return array<string, ?string> */
    private function valeurs(Lead $lead): array
    {
        $s = $this->company->get();
        $contact = trim((string) $lead->getContactName());

        return [
            'prenom' => '' !== $contact ? explode(' ', $contact)[0] : null,
            'contact' => '' !== $contact ? $contact : null,
            'entreprise' => $lead->getCompanyName(),
            'ville' => $lead->getCity(),
            'mon_entreprise' => $s->getName(),
            'mon_telephone' => $s->getPhone(),
            'signature' => $s->getEmailSignature(),
        ];
    }
}
