<?php

namespace livehand\seo\helpers;

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Throwable;

/**
 * Currency details for prices in structured data, from moneyphp (a Craft
 * dependency, so available without any store plugin).
 */
final class Currencies
{
    /** Digits after the decimal point for a currency: 2 for USD, 0 for JPY; 2 when unknown. */
    public static function decimals(string $currency): int
    {
        try {
            return (new ISOCurrencies())->subunitFor(new Currency($currency));
        } catch (Throwable) {
            return 2;
        }
    }

    /** A price as structured data wants it: "12.50", "1200" for JPY. */
    public static function format(float $price, string $currency): string
    {
        return number_format($price, self::decimals($currency), '.', '');
    }
}
