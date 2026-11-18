<?php

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const PRICING = [
    'object' => 'pricing',
    'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
    'tokens' => [
        'characters_per_text_token' => 4,
        'text_token_variance' => 0.15,
        'per_reference_image' => 765,
        'output' => [
            'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
            'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
            'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
        ],
        'reasoning' => ['low' => ['min' => 0, 'max' => 500], 'medium' => ['min' => 200, 'max' => 2000], 'high' => ['min' => 1000, 'max' => 8000]],
    ],
];

beforeEach(function () {
    config([
        'services.pixelforge.base_url' => 'https://pf.test/v1',
        'services.pixelforge.api_key' => 'pk_test',
        'services.pixelforge.webhook_secret' => 'whsec_test',
    ]);
});

function remote(Generation $g, string $status, array $extra = []): array
{
    return array_merge([
        'id' => 'gen_1', 'object' => 'generation', 'status' => $status,
        'metadata' => ['ref' => $g->ref], 'rates' => PRICING['rates'],
        'created_at' => '2026-11-18T10:00:00Z', 'usage' => null, 'image_url' => null, 'error' => null,
    ], $extra);
}

function succeeded(Generation $g): array
{
    return remote($g, 'succeeded', [
        'usage' => ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184, 'total_tokens' => 10411],
        'image_url' => 'https://pf.test/images/gen_1.png',
        'image_url_expires_at' => '2026-11-19T10:00:30Z',
        'completed_at' => '2026-11-18T10:00:30Z',
    ]);
}

function sendWebhook(array $event, string $secret = 'whsec_test', ?int $t = null)
{
    $body = json_encode($event);
    $t ??= time();
    $sig = hash_hmac('sha256', $t.'.'.$body, $secret);

    return test()->call('POST', '/webhooks/pixelforge', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => "t={$t},v1={$sig}",
    ], $body);
}

function pfEvent(string $id, string $type, array $object): array
{
    return ['id' => $id, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
}

function userWithCredit(int $usd = 1): User
{
    $user = User::factory()->create();
    $user->creditTransactions()->create(['type' => 'grant', 'amount_nano' => $usd * Money::NANO_PER_USD]);

    return $user;
}

function submit(User $user, array $data = []): Generation
{
    test()->actingAs($user)->post('/generations', array_merge([
        'prompt' => 'A lighthouse at dawn', 'size' => '1536x1024', 'quality' => 'high',
        'reference_images' => ['https://example.com/a.png'],
    ], $data))->assertRedirect('/generations');

    return Generation::latest('id')->first();
}

it('reserves the maximum price, then charges exactly cost plus 25% once', function () {
    Queue::fake();
    Http::fake(['pf.test/v1/pricing' => Http::response(PRICING)]);
    $user = userWithCredit();

    $g = submit($user);
    Queue::assertPushed(SubmitGeneration::class);
    expect($user->balanceNano())->toBe(Money::NANO_PER_USD - $g->max_price_nano);

    sendWebhook(pfEvent('evt_1', 'generation.succeeded', succeeded($g)))->assertNoContent();

    $g->refresh();
    // 12x5 + 765x10 + 6450x40 + 3184x12.5 per 1M = $0.305510 provider cost
    expect($g->status)->toBe('succeeded')
        ->and($g->provider_cost_nano)->toBe(305_510_000)
        ->and($g->price_nano)->toBe(381_887_500)
        ->and($user->balanceNano())->toBe(Money::NANO_PER_USD - 381_887_500);
});

it('records a duplicated webhook only once', function () {
    Queue::fake();
    Http::fake(['pf.test/v1/pricing' => Http::response(PRICING)]);
    $user = userWithCredit();
    $g = submit($user);

    $e = pfEvent('evt_dup', 'generation.succeeded', succeeded($g));
    sendWebhook($e)->assertNoContent();
    sendWebhook($e)->assertNoContent();
    // Same outcome under a different event id (e.g. a resend) still charges once.
    sendWebhook(pfEvent('evt_other', 'generation.succeeded', succeeded($g)))->assertNoContent();

    expect($g->transactions()->where('type', 'charge')->count())->toBe(1)
        ->and($user->balanceNano())->toBe(Money::NANO_PER_USD - 381_887_500);
});

it('never moves a finished generation back when events arrive out of order', function () {
    Queue::fake();
    Http::fake(['pf.test/v1/pricing' => Http::response(PRICING)]);
    $g = submit(userWithCredit());

    sendWebhook(pfEvent('evt_s', 'generation.succeeded', succeeded($g)));
    sendWebhook(pfEvent('evt_p', 'generation.processing', remote($g, 'processing')));

    expect($g->refresh()->status)->toBe('succeeded');
});

it('matches a webhook that arrives before the create call returned', function () {
    Queue::fake();
    Http::fake(['pf.test/v1/pricing' => Http::response(PRICING)]);
    $g = submit(userWithCredit());
    expect($g->pixelforge_id)->toBeNull();

    sendWebhook(pfEvent('evt_early', 'generation.processing', remote($g, 'processing')));

    expect($g->refresh())->status->toBe('processing')->pixelforge_id->toBe('gen_1');
});

it('charges nothing for a failed generation', function () {
    Queue::fake();
    Http::fake(['pf.test/v1/pricing' => Http::response(PRICING)]);
    $user = userWithCredit();
    $g = submit($user);

    sendWebhook(pfEvent('evt_f', 'generation.failed', remote($g, 'failed', ['error' => ['code' => 'generation_failed', 'message' => 'No image']])));

    expect($g->refresh()->status)->toBe('failed')
        ->and($g->price_nano)->toBeNull()
        ->and($user->balanceNano())->toBe(Money::NANO_PER_USD);
});

it('rejects webhooks with a bad or stale signature', function () {
    $e = pfEvent('evt_x', 'ping', []);
    sendWebhook($e, 'wrong_secret')->assertStatus(400);
    sendWebhook($e, 'whsec_test', time() - 3600)->assertStatus(400);
    sendWebhook($e)->assertNoContent();
});

it('retries an overloaded create with the same idempotency key', function () {
    Http::fake([
        'pf.test/v1/pricing' => Http::response(PRICING),
        'pf.test/v1/generations' => Http::sequence()
            ->push(['error' => ['code' => 'overloaded', 'type' => 'api_error', 'message' => 'Overloaded']], 503, ['Retry-After' => '2'])
            ->push(['id' => 'gen_1', 'status' => 'queued'], 202),
    ]);
    Queue::fake();
    $g = submit(userWithCredit());

    $job = new SubmitGeneration($g->id);
    $job->withFakeQueueInteractions();
    $job->handle(app(App\Services\Pixelforge\PixelforgeClient::class), app(App\Services\GenerationService::class));
    $job->assertReleased(2);

    Http::assertSent(fn ($r) => $r->url() === 'https://pf.test/v1/generations' && $r->header('Idempotency-Key')[0] === $g->ref);
});

it('releases the reservation when Pixelforge blocks the prompt', function () {
    Http::fake([
        'pf.test/v1/pricing' => Http::response(PRICING),
        'pf.test/v1/generations' => Http::response(['error' => ['code' => 'content_policy_violation', 'type' => 'invalid_request_error', 'message' => 'Rejected']], 400),
    ]);
    $user = userWithCredit();
    $g = submit($user, ['prompt' => 'test [blocked]']); // queue is sync in tests

    expect($g->refresh()->status)->toBe('rejected')
        ->and($user->balanceNano())->toBe(Money::NANO_PER_USD);
});

it('blocks a generation the user cannot afford', function () {
    Http::fake(['pf.test/v1/pricing' => Http::response(PRICING)]);
    $user = User::factory()->create();

    $this->actingAs($user)->post('/generations', ['prompt' => 'x', 'size' => '1024x1024', 'quality' => 'low'])
        ->assertSessionHasErrors('prompt');
    expect(Generation::count())->toBe(0);
});
