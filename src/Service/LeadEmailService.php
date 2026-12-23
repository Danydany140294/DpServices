<?php

namespace App\Service;

use App\Entity\Lead;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Envoi brut d'un e-mail de prospection. N'appeler QUE depuis
 * App\Service\Prospection\ProspectionSender, qui applique les règles de la
 * décision 5 (professionnels seulement, opposition, plafond, simulation).
 */
class LeadEmailService
{
    public function __construct(private MailerInterface $mailer)
    {
    }

    public function sendProspectionEmail(Lead $lead, string $subject, string $body, ?string $unsubscribeUrl = null): void
    {
        if (!$lead->getEmail()) {
            throw new \RuntimeException('Ce prospect n\'a pas d\'adresse email.');
        }

        $email = (new Email())
            ->to($lead->getEmail())
            ->subject(trim((string) preg_replace('/[\r\n]+/', ' ', $subject)))
            ->text($body)
            // Le texte est écrit par un humain ou proposé par l'IA : jamais interprété comme du HTML.
            ->html(nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')));

        if (null !== $unsubscribeUrl) {
            // Désinscription en un clic depuis le logiciel de messagerie (RFC 8058).
            $email->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>');
            $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }

        $this->mailer->send($email);
    }
}
