<?php

use App\Support\Money;

it('matches the docs worked example exactly', function () {
    // High, 1536x1024, 115 text tokens, 2 reference images, 8,000 reasoning tokens = $0.373875000
    $nano = Money::tokenCostNano(115, '5.00')
        + Money::tokenCostNano(1530, '10.00')
        + Money::tokenCostNano(6450, '40.00')
        + Money::tokenCostNano(8000, '12.50');

    expect($nano)->toBe(373_875_000)
        ->and(Money::nanoToUsd($nano))->toBe('0.373875000');
});

it('prices a single token exactly', function () {
    expect(Money::tokenCostNano(1, '1.00'))->toBe(1_000); // $0.000001
});

it('adds the 25% markup and rounds the sub-nano remainder up', function () {
    expect(Money::withMarkup(400, 25))->toBe(500)
        ->and(Money::withMarkup(1, 25))->toBe(2); // 1.25 nano -> 2
});

it('converts usage cost strings without floats', function () {
    expect(Money::usdToNano('0.169080000'))->toBe(169_080_000)
        ->and(Money::format(57_656_250))->toBe('$0.05765625')
        ->and(Money::format(1_000_000_000))->toBe('$1.00');
});
