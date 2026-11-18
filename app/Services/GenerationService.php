<?php

namespace App\Services;

use App\Jobs\PollGeneration;
use App\Jobs\SubmitGeneration;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The one place where generations change state and money moves.
 *
 * Money flow per generation, all in the credit_transactions ledger:
 *   hold     -max price  when the user submits (so they can't overspend)
 *   release  +max price  when it ends (succeeded, failed or rejected)
 *   charge   -price      only when it succeeded
 * Each type exists at most once per generation (unique index), and the status
 * check below runs inside a locked transaction, so a duplicate or late
 * webhook can never charge twice or revive a finished generation.
 */
class GenerationService
{
    public function __construct(private Pricing $pricing) {}

    /** @param array{prompt:string,size:string,quality:string,reference_images:array<int,string>} $input */
    public function create(User $user, array $input): Generation
    {
        $estimate = $this->pricing->estimateProviderCost(
            $input['prompt'], $input['size'], $input['quality'], count($input['reference_images']),
        );
        $estimatedPrice = $this->pricing->userPrice($estimate['estimate']);
        $maxPrice = $this->pricing->userPrice($estimate['max']);

        $generation = DB::transaction(function () use ($user, $input, $estimatedPrice, $maxPrice) {
            // Lock the user row so two quick submits can't both pass the balance check.
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($user->balanceNano() < $maxPrice) {
                throw ValidationException::withMessages([
                    'prompt' => 'Not enough credits. This image can cost up to '.Money::format($maxPrice).'; buy more credits to continue.',
                ]);
            }

            $generation = $user->generations()->create([
                'ref' => (string) Str::uuid(),
                'status' => 'pending',
                'prompt' => $input['prompt'],
                'size' => $input['size'],
                'quality' => $input['quality'],
                'reference_images' => array_values($input['reference_images']),
                'estimated_price_nano' => $estimatedPrice,
                'max_price_nano' => $maxPrice,
            ]);

            $this->ledger($generation, 'hold', -$maxPrice, 'Reserved until the image finishes');

            return $generation;
        });

        SubmitGeneration::dispatch($generation->id)->afterCommit();

        return $generation;
    }

    /**
     * Apply a Pixelforge generation object (from the create response, a webhook
     * or a poll). Safe to call any number of times, in any order.
     */
    public function applyRemote(array $remote): ?Generation
    {
        return DB::transaction(function () use ($remote) {
            $generation = $this->findForRemote($remote);
            if (! $generation) {
                return null;
            }

            $generation->pixelforge_id ??= $remote['id'] ?? null;
            $generation->rates ??= $remote['rates'] ?? null;
            $generation->accepted_at ??= isset($remote['created_at']) ? Carbon::parse($remote['created_at']) : now();

            $status = $remote['status'] ?? null;

            if ($status && $generation->canMoveTo($status)) {
                $generation->status = $status;

                if ($status === 'succeeded') {
                    $this->settleSucceeded($generation, $remote);
                } elseif ($status === 'failed') {
                    $generation->error_code = $remote['error']['code'] ?? 'generation_failed';
                    $generation->error_message = $remote['error']['message'] ?? 'The generation failed.';
                    $generation->provider_completed_at = isset($remote['completed_at']) ? Carbon::parse($remote['completed_at']) : now();
                    $this->ledger($generation, 'release', $generation->max_price_nano, 'Released: generation failed, not charged');
                }
            } elseif ($generation->status === 'succeeded' && ! empty($remote['image_url'])) {
                // A later read of a finished generation may carry a fresh signed URL.
                $generation->image_url = $remote['image_url'];
                $generation->image_url_expires_at = Carbon::parse($remote['image_url_expires_at']);
            }

            $generation->save();

            return $generation;
        });
    }

    /** Pixelforge never accepted it (content policy, invalid input, or retries exhausted). Nothing is charged. */
    public function reject(Generation $generation, string $code, string $message): void
    {
        DB::transaction(function () use ($generation, $code, $message) {
            $generation = Generation::whereKey($generation->id)->lockForUpdate()->first();
            if (! $generation->canMoveTo('rejected')) {
                return;
            }

            $generation->update(['status' => 'rejected', 'error_code' => $code, 'error_message' => $message]);
            $this->ledger($generation, 'release', $generation->max_price_nano, 'Released: not accepted by Pixelforge, not charged');
        });
    }

    public function schedulePoll(Generation $generation, int $delaySeconds = 30): void
    {
        PollGeneration::dispatch($generation->id)->delay(now()->addSeconds($delaySeconds));
    }

    private function settleSucceeded(Generation $generation, array $remote): void
    {
        $rates = $remote['rates'] ?? $generation->rates;
        $cost = $this->pricing->actualProviderCost($remote['usage'], $rates);
        $price = $this->pricing->userPrice($cost);

        $generation->fill([
            'usage' => $remote['usage'],
            'rates' => $rates,
            'provider_cost_nano' => $cost,
            'price_nano' => $price,
            'image_url' => $remote['image_url'] ?? null,
            'image_url_expires_at' => isset($remote['image_url_expires_at']) ? Carbon::parse($remote['image_url_expires_at']) : null,
            'provider_completed_at' => isset($remote['completed_at']) ? Carbon::parse($remote['completed_at']) : now(),
            'error_code' => null,
            'error_message' => null,
        ]);

        $this->ledger($generation, 'release', $generation->max_price_nano, 'Released reservation');
        $this->ledger($generation, 'charge', -$price, 'Image generated');
    }

    private function findForRemote(array $remote): ?Generation
    {
        $query = Generation::query()->lockForUpdate();

        // Prefer our own ref from metadata: a webhook can arrive before the create call returned an id.
        if ($ref = $remote['metadata']['ref'] ?? null) {
            return $query->where('ref', $ref)->first();
        }

        return isset($remote['id']) ? $query->where('pixelforge_id', $remote['id'])->first() : null;
    }

    private function ledger(Generation $generation, string $type, int $amountNano, string $description): void
    {
        // firstOrCreate + the unique (generation_id, type) index: recorded once, ever.
        CreditTransaction::firstOrCreate(
            ['generation_id' => $generation->id, 'type' => $type],
            ['user_id' => $generation->user_id, 'amount_nano' => $amountNano, 'description' => $description],
        );
    }
}
