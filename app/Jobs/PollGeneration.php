<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\GenerationService;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fallback for lost webhooks: Pixelforge delivery isn't guaranteed, so while a
 * generation is unfinished we read its state every 30 seconds for up to an hour.
 * Webhooks usually finish it first, and then this job simply stops.
 */
class PollGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $generationId) {}

    public function handle(PixelforgeClient $client, GenerationService $service): void
    {
        $generation = Generation::find($this->generationId);
        if (! $generation || $generation->isFinal() || ! $generation->pixelforge_id) {
            return;
        }

        try {
            $generation = $service->applyRemote($client->getGeneration($generation->pixelforge_id)) ?? $generation;
        } catch (PixelforgeException $e) {
            if ($e->isRetryable()) {
                $this->release(max($e->retryAfter ?? 0, 10));

                return;
            }
            throw $e;
        }

        if (! $generation->isFinal() && $generation->created_at->gt(now()->subHour())) {
            $service->schedulePoll($generation);
        }
    }
}
