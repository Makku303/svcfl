<?php

namespace App\Modules\Orders\Support;

class PaymentReferenceRedactor
{
    public static function display(?string $reference): ?string
    {
        if ($reference === null || ! self::containsCardCredentials($reference)) {
            return $reference;
        }

        return '[redacted]';
    }

    public static function containsCardCredentials(string $value): bool
    {
        return preg_match('/(?<!\d)\d(?:[\s-]*\d){12,18}(?!\d)/u', $value) === 1
            || preg_match('/\b(?:cvv|cvc|security\s+code|pin)\b/i', $value) === 1;
    }
}
