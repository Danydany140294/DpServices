<?php

namespace App\Service\Prospection;

use App\Service\ActivityLogService;
use App\Service\AppMode;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Session 4, point A4 : événements SMS envoyés par Brevo (webhook).
 *
 * Doc lue : developers.brevo.com/docs/transactional-webhooks (section SMS) —
 * champ « msg_status » : « replied » (avec « reply » et « to ») et « unsubscribed ».
 * Une réponse STOP ou une désinscription ajoute le numéro (empreinte seulement)
 * à la liste d'opposition, une seule fois. Les SMS de mission ne consultent pas
 * cette liste : un STOP ne bloque jamais un agent ni un client.
 *
 * Désactivé tant que BREVO_SMS_WEBHOOK_SECRET n'est pas renseigné (24 caractères
 * au moins), et toujours en démonstration. Brevo ne documente pas de signature :
 * le secret est un jeton partagé (en-tête X-Webhook-Token), comparé avec hash_equals.
 */
class SmsStopWebhookHandler
{
    public const MIN_SECRET_LENGTH = 24;
    private const STOP_WORDS = ['STOP', 'STOPSMS', 'STOP SMS', 'ARRET', 'ARRÊT', 'DESABONNER', 'DÉSABONNER', 'UNSUBSCRIBE'];

    public function __construct(
        private readonly OppositionService $oppositions,
        private readonly AppMode $appMode,
        private readonly ActivityLogService $journal,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::BREVO_SMS_WEBHOOK_SECRET)%')]
        private readonly ?string $secret = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return !$this->appMode->isDemo() && mb_strlen((string) $this->secret) >= self::MIN_SECRET_LENGTH;
    }

    public function isTokenValid(string $token): bool
    {
        return $this->isEnabled() && '' !== $token && hash_equals((string) $this->secret, $token);
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return bool vrai si le numéro a été (ou était déjà) mis en opposition
     */
    public function handle(array $event): bool
    {
        $status = strtolower((string) ($event['msg_status'] ?? $event['event'] ?? ''));
        $isStop = match ($status) {
            'unsubscribed', 'unsubscribe' => true,
            'replied', 'reply' => self::isStopReply((string) ($event['reply'] ?? '')),
            default => false,
        };
        $to = trim((string) ($event['to'] ?? ''));
        if (!$isStop || '' === $to) {
            return false;
        }
        // Brevo envoie « 33612345678 » (sans « + ») : même forme que nos numéros normalisés.
        if (ctype_digit($to) && !str_starts_with($to, '0')) {
            $to = '+'.$to;
        }
        $hash = ProspectionSender::phoneHash($to);
        try {
            $this->oppositions->opposeHashes(null, $hash, 'replied' === $status ? 'sms_stop' : 'sms_desinscription');
        } catch (UniqueConstraintViolationException) {
            // Même événement reçu deux fois en même temps : déjà enregistré.
            return true;
        }
        $this->journal->log('Opposition reçue par SMS', sprintf('Numéro se terminant par %s ajouté à la liste d\'opposition (%s)', substr($to, -2), 'replied' === $status ? 'réponse STOP' : 'désinscription'));
        $this->logger->info('Webhook SMS : opposition enregistrée', ['suffix' => substr($to, -2), 'status' => $status]);

        return true;
    }

    public static function isStopReply(string $reply): bool
    {
        $r = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $reply) ?? ''));
        $r = rtrim($r, ' .!');

        return in_array($r, self::STOP_WORDS, true);
    }
}
