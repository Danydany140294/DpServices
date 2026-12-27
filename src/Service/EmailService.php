<?php

namespace App\Service;

use App\Service\Company\CompanySettingsProvider;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\RequestContext;
use Twig\Environment;

/**
 * E-mails transactionnels. Toute donnée saisie par un utilisateur (prénom, nom
 * de logement…) est échappée avant d'être insérée dans le HTML : un nom piégé
 * ne doit jamais devenir du code dans la boîte mail du destinataire.
 * L'expéditeur vient de la configuration du mailer (config/packages/mailer.yaml).
 * LOT 9.1 b : un seul gabarit HTML (templates/emails/_gabarit.html.twig), photo d'ambiance en haut,
 * lisible images bloquées ; la version texte de chaque e-mail est gardée. Règles d'envoi inchangées.
 */
class EmailService
{
    public function __construct(
        private MailerInterface $mailer,
        private CompanySettingsProvider $company,
        private Environment $twig,
        private RequestContext $contexte,
    ) {
    }

    /**
     * @param list<string>                                 $blocs  paragraphes en HTML déjà échappé
     * @param list<array{libelle: string, valeur: string}> $liste  lignes « libellé : valeur » (texte brut, échappé par Twig)
     * @param array{url: string, texte: string}|null       $bouton
     */
    public function gabarit(string $titre, array $blocs, array $liste = [], ?array $bouton = null, ?string $preheader = null, bool $signature = true): string
    {
        $company = $this->company->get();

        return $this->twig->render('emails/_gabarit.html.twig', [
            'titre' => $titre, 'blocs' => $blocs, 'liste' => $liste, 'bouton' => $bouton, 'preheader' => $preheader,
            'signature' => $signature ? 'Cordialement,'."\n".$company->getEmailSignature() : null,
            'entreprise' => $company->getName(),
            'photo' => $this->base().'/images/ambiance/courriel-bandeau.jpg',
        ]);
    }

    /** Adresse du site (requête en cours, sinon DEFAULT_URI pour les commandes planifiées). */
    private function base(): string
    {
        $c = $this->contexte;
        $port = ('http' === $c->getScheme() && 80 !== $c->getHttpPort()) ? ':'.$c->getHttpPort() : (('https' === $c->getScheme() && 443 !== $c->getHttpsPort()) ? ':'.$c->getHttpsPort() : '');

        return $c->getScheme().'://'.$c->getHost().$port.rtrim($c->getBaseUrl(), '/');
    }

    /** Partie 2 a : réponse vers l'e-mail de contact de l'entreprise, s'il est renseigné. */
    private function send(Email $email): void
    {
        $contact = $this->company->get()->getEmail();
        if (null !== $contact && [] === $email->getReplyTo()) {
            $email->replyTo($contact);
        }
        $this->mailer->send($email);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function oneLine(string $value): string
    {
        return trim(preg_replace('/[\r\n]+/', ' ', $value) ?? '');
    }

    public function sendMissionAssigned(string $to, string $firstname, string $property, string $date, string $time): void
    {
        $email = (new Email())
            ->to($to)
            ->subject('Nouvelle mission assignée — '.self::oneLine($property))
            ->text(
                "Nouvelle mission, $firstname !\n\n".
                "Une nouvelle mission vous a été assignée :\n".
                "- Logement : $property\n- Date : $date\n- Heure : $time\n\n".
                'Connectez-vous sur DP Services pour voir les détails.'
            )
            ->html($this->gabarit('Nouvelle mission, '.$firstname.' !', ['Une nouvelle mission vous a été assignée :'], [
                ['libelle' => 'Logement', 'valeur' => $property], ['libelle' => 'Date', 'valeur' => $date], ['libelle' => 'Heure', 'valeur' => $time],
            ], null, 'Mission du '.$date.' à '.$time, false));

        $this->send($email);
    }

    public function sendMissionCompleted(string $to, string $firstname, string $property, string $date): void
    {
        $email = (new Email())
            ->to($to)
            ->subject('Mission terminée — '.self::oneLine($property))
            ->text("Mission terminée !\n\n- Logement : $property\n- Date : $date")
            ->html($this->gabarit('Mission terminée !', ['La mission suivante a été marquée comme terminée :'], [
                ['libelle' => 'Logement', 'valeur' => $property], ['libelle' => 'Date', 'valeur' => $date],
            ], null, null, false));

        $this->send($email);
    }

    /**
     * Lien d'activation de compte (décision 7) : aucun mot de passe n'est envoyé.
     */
    public function sendActivationLink(string $to, string $firstname, string $url, \DateTimeInterface $expiresAt): void
    {
        $limit = $expiresAt->format('d/m/Y à H:i');
        $email = (new Email())
            ->to($to)
            ->subject('Activez votre compte DP Services')
            ->text(
                "Bonjour $firstname,\n\n".
                "Un compte DP Services a été créé pour vous. Pour choisir votre mot de passe, ouvrez ce lien :\n$url\n\n".
                "Ce lien ne fonctionne qu'une fois et expire le $limit.\n".
                "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message."
            )
            ->html($this->gabarit('Bonjour '.$firstname.',', [
                'Un compte DP Services a été créé pour vous. Pour choisir votre mot de passe, cliquez sur le bouton ci-dessous.',
                'Ce lien ne fonctionne qu’une fois et expire le '.self::e($limit).'.',
                'Si vous n’êtes pas à l’origine de cette demande, ignorez ce message.',
            ], [], ['url' => $url, 'texte' => 'Activer mon compte'], 'Choisissez votre mot de passe', false));

        $this->send($email);
    }

    /** Partie 5 : alerte d'une demande reçue par la vitrine (code postal et lien seulement). */
    public function sendVitrineAlerte(string $to, string $firstname, string $cp, bool $horsZone, string $url): void
    {
        $quoi = $horsZone ? 'Un visiteur hors zone (code postal '.$cp.') souhaite être prévenu.' : 'Nouvelle demande de devis reçue par la vitrine (code postal '.$cp.').';
        $email = (new Email())
            ->to($to)
            ->subject($horsZone ? 'Vitrine : visiteur hors zone' : 'Vitrine : nouvelle demande de devis')
            ->text("Bonjour $firstname,

$quoi
Ouvrir la demande (connexion requise) :
$url
")
            ->html($this->gabarit('Bonjour '.self::e($firstname).',', [self::e($quoi)], [], ['url' => $url, 'texte' => 'Ouvrir la demande'], $horsZone ? 'Visiteur hors zone' : 'Nouvelle demande de devis', false));

        $this->send($email);
    }

    /** Partie 2 b : lien « mot de passe oublié ». */
    public function sendPasswordResetLink(string $to, string $firstname, string $url, int $minutes): void
    {
        $email = (new Email())
            ->to($to)
            ->subject('Réinitialisation de votre mot de passe DP Services')
            ->text(
                "Bonjour $firstname,\n\n".
                "Pour choisir un nouveau mot de passe, ouvrez ce lien :\n$url\n\n".
                "Ce lien ne fonctionne qu'une fois et pendant $minutes minutes.\n".
                "Si vous n'avez rien demandé, ignorez ce message : votre mot de passe actuel reste valable."
            )
            ->html($this->gabarit('Bonjour '.$firstname.',', [
                'Pour choisir un nouveau mot de passe, cliquez sur le bouton ci-dessous.',
                'Ce lien ne fonctionne qu’une fois et pendant '.$minutes.' minutes.',
                'Si vous n’avez rien demandé, ignorez ce message : votre mot de passe actuel reste valable.',
            ], [], ['url' => $url, 'texte' => 'Choisir un nouveau mot de passe'], 'Lien valable '.$minutes.' minutes', false));

        $this->send($email);
    }

    /** Partie 2 a : $numero est le numéro affiché (DEV-2026-001, ou « N° 12 » pour un ancien devis). */
    public function sendDevis(string $to, string $companyName, string $pdfContent, string $numero): void
    {
        $societe = (string) $this->company->get()->getName();
        $fichier = 'devis-'.(preg_replace('/[^A-Za-z0-9-]+/', '', str_replace('N° ', '', $numero)) ?: 'devis').'.pdf';
        $email = (new Email())
            ->to($to)
            ->subject('Votre devis '.$numero.' — '.$societe)
            ->text("Bonjour,\n\nVeuillez trouver ci-joint votre devis $numero établi par $societe.\n\nCordialement,\n".$this->company->get()->getEmailSignature())
            ->html($this->gabarit('Bonjour,', [
                'Veuillez trouver ci-joint votre devis '.self::e($numero).' établi par '.self::e($societe).'.',
                'N’hésitez pas à nous contacter pour toute question.',
            ], [], null, 'Votre devis '.$numero))
            ->attach($pdfContent, $fichier, 'application/pdf');

        $this->send($email);
    }

    /** Session 4, point A1 : rapport mensuel d'un propriétaire, en pièce jointe. */
    public function sendOwnerMonthlyReport(string $to, string $firstname, string $monthLabel, string $pdfContent, string $filename): void
    {
        $company = $this->company->get();
        $email = (new Email())
            ->to($to)
            ->subject(sprintf('Votre rapport de %s — %s', $monthLabel, self::oneLine($company->getName())))
            ->text("Bonjour $firstname,\n\nVous trouverez ci-joint le récapitulatif des ménages de $monthLabel.\nCe document n'est pas une facture.\n\nCordialement,\n".$company->getEmailSignature())
            ->html($this->gabarit('Bonjour '.$firstname.',', [
                'Vous trouverez ci-joint le récapitulatif des ménages de '.self::e($monthLabel).'.',
                'Ce document n’est pas une facture.',
            ], [], null, 'Votre rapport de '.$monthLabel))
            ->attach($pdfContent, $filename, 'application/pdf');

        $this->send($email);
    }
}
