<?php

namespace App\Service\Sms;

/**
 * Normalise un numéro français vers le format international attendu par Brevo.
 * Exemple (numéro fictif) : "06 39 98 00 00" -> "+33639980000".
 */
final class PhoneNumberNormalizer
{
    public static function normalize(string $phone): string
    {
        $phone = preg_replace('/[\s.\-()]/', '', trim($phone)) ?? '';

        if (str_starts_with($phone, '+')) {
            return $phone;
        }
        if (str_starts_with($phone, '0033')) {
            return '+'.substr($phone, 2);
        }
        if (str_starts_with($phone, '0')) {
            return '+33'.substr($phone, 1);
        }

        return $phone;
    }
}
