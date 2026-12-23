<?php

namespace App\Support;

class PhoneNumber
{
    public const REGEX = '/\A\+?[0-9]{7,15}\z/';

    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY),
            str_split('01234567890123456789')
        );

        $normalized = strtr(trim($value), $digits);
        $normalized = str_replace([' ', '-', '(', ')'], '', $normalized);

        return $normalized === '' ? null : $normalized;
    }

    public static function isValid(?string $value): bool
    {
        $normalized = self::normalize($value);

        return $normalized !== null && preg_match(self::REGEX, $normalized) === 1;
    }
}
