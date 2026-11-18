<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * All money in the app is integer nanodollars (1 USD = 1,000,000,000 nano).
 * Pixelforge reports amounts with nine decimal places, so nanodollars hold
 * every provider amount exactly, and integers never drift like floats do.
 */
final class Money
{
    public const NANO_PER_USD = 1_000_000_000;

    /** "0.046125000" -> 46125000. Fails loudly if the value has sub-nano precision. */
    public static function usdToNano(string $usd): int
    {
        return BigDecimal::of($usd)->multipliedBy(self::NANO_PER_USD)->toScale(0)->toInt();
    }

    /** 46125000 -> "0.046125000" (exact, nine decimals, like Pixelforge's cost_usd). */
    public static function nanoToUsd(int $nano): string
    {
        return (string) BigDecimal::ofUnscaledValue($nano, 9);
    }

    /** Human display: at least two decimals, trailing zeros trimmed, e.g. "$0.057656". */
    public static function format(int $nano): string
    {
        $usd = rtrim(rtrim(self::nanoToUsd(abs($nano)), '0'), '.');
        [$whole, $fraction] = array_pad(explode('.', $usd, 2), 2, '');

        return ($nano < 0 ? '-' : '').'$'.$whole.'.'.str_pad($fraction, 2, '0');
    }

    /**
     * Cost of $tokens at $ratePerMillion USD per 1M tokens, in nanodollars.
     * Exact: rate x tokens / 1,000,000, with no rounding unless the result has sub-nano digits.
     */
    public static function tokenCostNano(int $tokens, string $ratePerMillion): int
    {
        return BigDecimal::of($ratePerMillion)
            ->multipliedBy($tokens)
            ->multipliedBy(self::NANO_PER_USD)
            ->dividedBy(1_000_000, 0, RoundingMode::Up)
            ->toInt();
    }

    /**
     * What the user pays for a provider cost: cost plus the markup.
     * A 25% markup can leave a fraction of a nanodollar (cost x 5/4); we round up,
     * so the platform never loses money, by at most 0.75 nanodollar per generation.
     */
    public static function withMarkup(int $costNano, int $markupPercent): int
    {
        return BigDecimal::of($costNano)
            ->multipliedBy(100 + $markupPercent)
            ->dividedBy(100, 0, RoundingMode::Up)
            ->toInt();
    }
}
