<?php

namespace App\Support;

class DonationQuantity
{
    public const UNITS = ['kg', 'g', 'l', 'ml', 'item', 'loaf', 'box', 'meal', 'portion'];

    private const ALIASES = [
        'kg' => ['kg', 'kgs', 'kilogram', 'kilograms', 'كغ', 'كجم', 'كيلوغرام', 'كيلو'],
        'g' => ['g', 'gram', 'grams', 'غ', 'غرام', 'جرام'],
        'l' => ['l', 'liter', 'liters', 'litre', 'litres', 'لتر', 'لترات'],
        'ml' => ['ml', 'milliliter', 'milliliters', 'millilitre', 'millilitres', 'مل', 'ملليلتر'],
        'item' => ['item', 'items', 'piece', 'pieces', 'قطعة', 'قطع'],
        'loaf' => ['loaf', 'loaves', 'رغيف', 'أرغفة'],
        'box' => ['box', 'boxes', 'علبة', 'علب', 'صندوق', 'صناديق'],
        'meal' => ['meal', 'meals', 'وجبة', 'وجبات'],
        'portion' => ['portion', 'portions', 'serving', 'servings', 'حصة', 'حصص'],
    ];

    public static function fromText(string $text): ?array
    {
        $digits = array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789.'));
        $text = strtr(trim($text), $digits);
        if (!preg_match('/\A([0-9]{1,9}(?:\.[0-9]{1,3})?)\s*([^\d\s].*)\z/u', $text, $matches) || (float) $matches[1] <= 0) {
            return null;
        }

        foreach (self::ALIASES as $unit => $aliases) {
            if (in_array(mb_strtolower($matches[2]), $aliases, true)) {
                return ['original_quantity' => $matches[1], 'unit' => $unit];
            }
        }

        return null;
    }

    public static function remaining(?string $original, string $status): ?string
    {
        return $original === null || $status === 'available' ? $original : '0';
    }

    /**
     * Compute equivalent 2-person meals for a given quantity and unit.
     */
    public static function mealEquivalent(?float $quantity, ?string $unit): ?float
    {
        if ($quantity === null || $quantity <= 0 || $unit === null) {
            return null;
        }

        $factor = match ($unit) {
            'meal', 'portion', 'box' => 1.0,
            'kg', 'l' => 2.0,
            'g', 'ml' => 0.002,
            'loaf', 'item' => 0.5,
            default => null,
        };

        return $factor === null ? null : round($quantity * $factor, 3);
    }
}
