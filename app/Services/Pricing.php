<?php

namespace App\Services;

use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;

/**
 * Turns Pixelforge token counts into money.
 *
 * Before a generation runs, two token counts are unknown: input text tokens
 * (the real count is within the published variance of ceil(chars / 4)) and
 * reasoning tokens (a range per quality). So we quote three numbers:
 * the lowest possible, a typical estimate (text estimate + mid reasoning)
 * and the highest possible. The highest is what we reserve from the balance.
 */
class Pricing
{
    public const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    public function __construct(private PixelforgeClient $client) {}

    public function markupPercent(): int
    {
        return (int) config('services.pixelforge.markup_percent', 25);
    }

    /**
     * @return array{min:int, estimate:int, max:int, rates:array<string,string>, tokens:array<string,array{min:int,estimate:int,max:int}>}
     *   provider costs in nanodollars, before markup
     */
    public function estimateProviderCost(string $prompt, string $size, string $quality, int $referenceImages, ?array $pricing = null): array
    {
        $pricing ??= $this->client->pricing();
        $rates = $pricing['rates'];
        $t = $pricing['tokens'];

        $textEstimate = (int) ceil(mb_strlen($prompt) / max(1, (int) $t['characters_per_text_token']));
        $variance = (float) $t['text_token_variance'];
        // Integer percentages avoid float edge cases: 0.15 -> 15.
        $variancePct = (int) round($variance * 100);

        $tokens = [
            'input_text_tokens' => [
                'min' => intdiv($textEstimate * (100 - $variancePct), 100),
                'estimate' => $textEstimate,
                'max' => intdiv($textEstimate * (100 + $variancePct) + 99, 100),
            ],
            'input_image_tokens' => array_fill_keys(['min', 'estimate', 'max'], $referenceImages * (int) $t['per_reference_image']),
            'output_tokens' => array_fill_keys(['min', 'estimate', 'max'], (int) $t['output'][$quality][$size]),
            'reasoning_tokens' => [
                'min' => (int) $t['reasoning'][$quality]['min'],
                'estimate' => intdiv((int) $t['reasoning'][$quality]['min'] + (int) $t['reasoning'][$quality]['max'], 2),
                'max' => (int) $t['reasoning'][$quality]['max'],
            ],
        ];

        $cost = ['min' => 0, 'estimate' => 0, 'max' => 0];
        foreach ($tokens as $type => $counts) {
            foreach ($cost as $bound => $_) {
                $cost[$bound] += Money::tokenCostNano($counts[$bound], $rates[$type]);
            }
        }

        return [...$cost, 'rates' => $rates, 'tokens' => $tokens];
    }

    /** Exact provider cost of a finished generation, from its usage and the rates fixed at creation. */
    public function actualProviderCost(array $usage, array $rates): int
    {
        $total = 0;
        foreach (self::TOKEN_TYPES as $type) {
            $total += Money::tokenCostNano((int) ($usage[$type] ?? 0), (string) $rates[$type]);
        }

        return $total;
    }

    public function userPrice(int $providerCostNano): int
    {
        return Money::withMarkup($providerCostNano, $this->markupPercent());
    }
}
