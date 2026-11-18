// Mirrors app/Support/Money.php and app/Services/Pricing.php so the page can
// estimate as the user types. All amounts are BigInt nanodollars; the server
// recomputes everything on submit and is the source of truth.

const NANO = 1_000_000_000n;

function decimalToNano(value: string): bigint {
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole) * NANO + BigInt((fraction + '000000000').slice(0, 9));
}

const ceilDiv = (a: bigint, b: bigint): bigint => (a + b - 1n) / b;

export function tokenCostNano(tokens: number, ratePerMillion: string): bigint {
    return ceilDiv(BigInt(tokens) * decimalToNano(ratePerMillion), 1_000_000n);
}

export function withMarkup(cost: bigint, markupPercent: number): bigint {
    return ceilDiv(cost * BigInt(100 + markupPercent), 100n);
}

export function formatNano(nano: bigint): string {
    const negative = nano < 0n;
    const abs = negative ? -nano : nano;
    const whole = abs / NANO;
    let fraction = (abs % NANO).toString().padStart(9, '0').replace(/0+$/, '');
    fraction = fraction.padEnd(2, '0');
    return `${negative ? '-' : ''}$${whole}.${fraction}`;
}

export type Pricing = {
    rates: Record<string, string>;
    tokens: {
        characters_per_text_token: number;
        text_token_variance: number;
        per_reference_image: number;
        output: Record<string, Record<string, number>>;
        reasoning: Record<string, { min: number; max: number }>;
    };
};

export function estimate(
    pricing: Pricing,
    markup: number,
    prompt: string,
    size: string,
    quality: string,
    refs: number,
) {
    const t = pricing.tokens;
    const chars = [...prompt].length;
    const text = Math.ceil(chars / t.characters_per_text_token);
    const variance = Math.round(t.text_token_variance * 100);
    const reasoning = t.reasoning[quality];
    const tokens = {
        input_text_tokens: {
            min: Math.floor((text * (100 - variance)) / 100),
            estimate: text,
            max: Math.floor((text * (100 + variance) + 99) / 100),
        },
        input_image_tokens: {
            min: refs * t.per_reference_image,
            estimate: refs * t.per_reference_image,
            max: refs * t.per_reference_image,
        },
        output_tokens: {
            min: t.output[quality][size],
            estimate: t.output[quality][size],
            max: t.output[quality][size],
        },
        reasoning_tokens: {
            min: reasoning.min,
            estimate: Math.floor((reasoning.min + reasoning.max) / 2),
            max: reasoning.max,
        },
    };
    const sum = (bound: 'min' | 'estimate' | 'max') =>
        Object.entries(tokens).reduce(
            (acc, [type, c]) =>
                acc + tokenCostNano(c[bound], pricing.rates[type]),
            0n,
        );

    return {
        min: withMarkup(sum('min'), markup),
        estimate: withMarkup(sum('estimate'), markup),
        max: withMarkup(sum('max'), markup),
        tokens,
    };
}
