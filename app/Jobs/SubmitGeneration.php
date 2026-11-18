<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\GenerationService;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends a generation to Pixelforge.
 *
 * Retries overloads, rate limits, concurrency limits and network errors with
 * Retry-After plus growing backoff, up to $tries attempts. Every attempt uses the
 * generation's ref as the Idempotency-Key, so a retry after a lost response
 * returns the same generation instead of creating (and billing) a second one.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public function __construct(public int $generationId) {}

    public function handle(PixelforgeClient $client, GenerationService $service): void
    {
        $generation = Generation::find($this->generationId);
        if (! $generation || $generation->status !== 'pending') {
            return; // Already accepted (possibly via an early webhook) or finished.
        }

        $generation->increment('submit_attempts');

        try {
            $remote = $client->createGeneration([
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $generation->reference_images,
                'metadata' => ['ref' => $generation->ref, 'user_id' => (string) $generation->user_id],
            ], $generation->ref);
        } catch (PixelforgeException $e) {
            if ($e->isRetryable() && $this->attempts() < $this->tries) {
                // Respect Retry-After, and back off further on each attempt (2, 4, 8 ... capped at 60s).
                $this->release(max($e->retryAfter ?? 0, min(60, 2 ** $this->attempts())));

                return;
            }

            $service->reject($generation, $e->errorCode ?? 'provider_error', $this->userMessage($e));

            return;
        }

        $service->applyRemote($remote);
        $service->schedulePoll($generation->fresh());
    }

    public function failed(?Throwable $e): void
    {
        if ($generation = Generation::find($this->generationId)) {
            app(GenerationService::class)->reject($generation, 'submit_failed', 'We could not send this to Pixelforge. You were not charged.');
        }
    }

    private function userMessage(PixelforgeException $e): string
    {
        return match ($e->errorCode) {
            'content_policy_violation' => 'Pixelforge rejected this prompt under its content policy. You were not charged.',
            'daily_limit_exceeded' => 'The daily image limit is used up. Try again after midnight UTC. You were not charged.',
            'validation_failed' => 'Pixelforge did not accept these settings: '.$e->getMessage().' You were not charged.',
            'overloaded', 'rate_limit_exceeded', 'concurrency_limit_exceeded', 'connection_error'
                => 'Pixelforge stayed busy after several retries. You were not charged; please try again.',
            default => 'Pixelforge did not accept this request ('.$e->getMessage().'). You were not charged.',
        };
    }
}
