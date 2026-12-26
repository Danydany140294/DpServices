<?php

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * LOT 3 : reconnaît les requêtes de la file d'envoi du téléphone (assets/js/agent.js), qui
 * demandent du JSON. Pour elles, une session expirée donne une réponse 401 en JSON, jamais une
 * redirection vers /login (fetch suivrait la redirection et croirait l'envoi réussi).
 */
final class JsonRequest
{
    public static function wants(Request $request): bool
    {
        return \in_array('application/json', $request->getAcceptableContentTypes(), true)
            || 'json' === $request->getPreferredFormat(null);
    }

    /** @return array{ok: false, login: true, message: string} */
    public static function loginPayload(): array
    {
        return [
            'ok' => false,
            'login' => true,
            'message' => 'Reconnectez-vous, vos photos sont gardées sur ce téléphone.',
        ];
    }
}
