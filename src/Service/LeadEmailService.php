<?php

namespace App\Service;

use App\Entity\Lead;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

class LeadEmailService
{
    public function __construct(private MailerInterface $mailer) {}

    public function sendProspectionEmail(Lead $lead, string $subject, string $body): void
    {
        if (!$lead->getEmail()) {
            throw new \Exception('Ce prospect n\'a pas d\'adresse email.');
        }

        $email = (new Email())
            ->from('dpservicesud@gmail.com')
            ->to($lead->getEmail())
            ->subject($subject)
            ->text($body)
            // Le texte est écrit par un humain ou proposé par l IA : jamais interprété comme du HTML.
            ->html(nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, "UTF-8")));

        $this->mailer->send($email);
    }

    public function sendGroupEmail(array $leads, string $subject, string $body): int
    {
        $sent = 0;
        foreach ($leads as $lead) {
            if ($lead->getEmail()) {
                try {
                    $this->sendProspectionEmail($lead, $subject, $body);
                    $sent++;
                } catch (\Throwable $e) {
                    // Continue
                }
            }
        }
        return $sent;
    }
}