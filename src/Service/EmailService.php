<?php

namespace App\Service;

use App\Service\Company\CompanySettingsProvider;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * E-mails transactionnels. Toute donnée saisie par un utilisateur (prénom, nom
 * de logement…) est échappée avant d'être insérée dans le HTML : un nom piégé
 * ne doit jamais devenir du code dans la boîte mail du destinataire.
 * L'expéditeur vient de la configuration du mailer (config/packages/mailer.yaml).
 */
class EmailService
{
    public function __construct(
        private MailerInterface $mailer,
        private CompanySettingsProvider $company,
    ) {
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
            ->html(
                '<h1>Nouvelle mission, '.self::e($firstname).' !</h1>'.
                '<p>Une nouvelle mission vous a été assignée :</p>'.
                '<ul>'.
                '<li><strong>Logement :</strong> '.self::e($property).'</li>'.
                '<li><strong>Date :</strong> '.self::e($date).'</li>'.
                '<li><strong>Heure :</strong> '.self::e($time).'</li>'.
                '</ul>'.
                '<p>Connectez-vous sur DP Services pour voir les détails.</p>'
            );

        $this->send($email);
    }

    public function sendMissionCompleted(string $to, string $firstname, string $property, string $date): void
    {
        $email = (new Email())
            ->to($to)
            ->subject('Mission terminée — '.self::oneLine($property))
            ->text("Mission terminée !\n\n- Logement : $property\n- Date : $date")
            ->html(
                '<h1>Mission terminée !</h1>'.
                '<p>La mission suivante a été marquée comme terminée :</p>'.
                '<ul>'.
                '<li><strong>Logement :</strong> '.self::e($property).'</li>'.
                '<li><strong>Date :</strong> '.self::e($date).'</li>'.
                '</ul>'
            );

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
            ->html(
                '<h1>Bonjour '.self::e($firstname).',</h1>'.
                '<p>Un compte DP Services a été créé pour vous. Pour choisir votre mot de passe, cliquez sur le lien ci-dessous :</p>'.
                '<p><a href="'.self::e($url).'">Activer mon compte</a></p>'.
                '<p>Ce lien ne fonctionne qu\'une fois et expire le '.self::e($limit).'.</p>'.
                '<p>Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message.</p>'
            );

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
            ->html(
                '<h1>Bonjour '.self::e($firstname).',</h1>'.
                '<p>Pour choisir un nouveau mot de passe, cliquez sur le lien ci-dessous :</p>'.
                '<p><a href="'.self::e($url).'">Choisir un nouveau mot de passe</a></p>'.
                '<p>Ce lien ne fonctionne qu\'une fois et pendant '.$minutes.' minutes.</p>'.
                '<p>Si vous n\'avez rien demandé, ignorez ce message : votre mot de passe actuel reste valable.</p>'
            );

        $this->send($email);
    }

    public function sendDevis(string $to, string $companyName, string $pdfContent, int $devisId): void
    {
        $email = (new Email())
            ->to($to)
            ->subject('Votre devis DP Services N°'.$devisId)
            ->text("Bonjour,\n\nVeuillez trouver ci-joint votre devis N°$devisId établi par ".$this->company->get()->getName().".\n\nCordialement,\n".$this->company->get()->getEmailSignature())
            ->html(
                '<h1>Bonjour,</h1>'.
                '<p>Veuillez trouver ci-joint votre devis N°'.$devisId.' établi par '.self::e($this->company->get()->getName()).'.</p>'.
                '<p>N\'hésitez pas à nous contacter pour toute question.</p>'.
                '<p>Cordialement,<br>'.self::e($this->company->get()->getEmailSignature()).'</p>'
            )
            ->attach($pdfContent, 'devis-'.$devisId.'.pdf', 'application/pdf');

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
            ->html(
                '<p>Bonjour '.self::e($firstname).',</p>'.
                '<p>Vous trouverez ci-joint le récapitulatif des ménages de '.self::e($monthLabel).'.<br>Ce document n’est pas une facture.</p>'.
                '<p>Cordialement,<br>'.self::e($company->getEmailSignature()).'</p>'
            )
            ->attach($pdfContent, $filename, 'application/pdf');

        $this->send($email);
    }
}
