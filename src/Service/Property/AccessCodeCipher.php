<?php

namespace App\Service\Property;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Partie 2 c : chiffrement des codes d'accès des logements (AES-256-GCM, openssl).
 *
 * Clé : variable d'environnement ACCESS_CODES_KEY = 32 octets en base64
 * (générer avec `openssl rand -base64 32`). Elle n'est JAMAIS dans le dépôt ni
 * dans la base : sans elle, les codes enregistrés sont illisibles. Voir
 * docs/VARIABLES.md (sauvegarde de la clé).
 *
 * Format stocké : "v1:" + base64(iv 12 octets . tag 16 octets . texte chiffré).
 * Le texte en clair n'est jamais journalisé ni conservé dans l'entité.
 */
final class AccessCodeCipher
{
    private const PREFIX = 'v1:';
    private const CIPHER = 'aes-256-gcm';

    private ?string $key;

    public function __construct(#[Autowire('%env(default::ACCESS_CODES_KEY)%')] ?string $base64Key)
    {
        $raw = null === $base64Key || '' === $base64Key ? false : base64_decode($base64Key, true);
        $this->key = false !== $raw && 32 === strlen($raw) ? $raw : null;
    }

    public function isConfigured(): bool
    {
        return null !== $this->key;
    }

    /** null ou texte vide => null (aucun code). */
    public function encrypt(?string $plain): ?string
    {
        $plain = trim((string) $plain);
        if ('' === $plain) {
            return null;
        }
        if (null === $this->key) {
            throw new \RuntimeException('ACCESS_CODES_KEY absente ou invalide : impossible d\'enregistrer des codes d\'accès.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, 'dp-access-codes');
        if (false === $cipher) {
            throw new \RuntimeException('Chiffrement impossible.');
        }

        return self::PREFIX.base64_encode($iv.$tag.$cipher);
    }

    /** Texte en clair, ou null si rien n'est enregistré. Lève une exception si la clé ne convient pas. */
    public function decrypt(?string $stored): ?string
    {
        if (null === $stored || '' === $stored) {
            return null;
        }
        if (null === $this->key || !str_starts_with($stored, self::PREFIX)) {
            throw new \RuntimeException('Codes d\'accès illisibles (clé absente ou différente de celle du chiffrement).');
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if (false === $raw || strlen($raw) < 29) {
            throw new \RuntimeException('Codes d\'accès illisibles (donnée abîmée).');
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'dp-access-codes');
        if (false === $plain) {
            throw new \RuntimeException('Codes d\'accès illisibles (clé différente de celle du chiffrement).');
        }

        return $plain;
    }
}
