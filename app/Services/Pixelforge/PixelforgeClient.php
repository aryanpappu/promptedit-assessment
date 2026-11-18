<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PixelforgeClient
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.pixelforge.base_url'), '/'))
            ->withToken((string) config('services.pixelforge.api_key'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /** Public pricing: rates and token rules. Cached briefly; read live, never hardcoded. */
    public function pricing(): array
    {
        return Cache::remember('pixelforge.pricing', now()->addMinutes(10), function () {
            return $this->send(fn () => Http::baseUrl(rtrim((string) config('services.pixelforge.base_url'), '/'))
                ->acceptJson()->connectTimeout(5)->timeout(15)->get('/pricing'));
        });
    }

    /**
     * POST /v1/generations. The idempotency key makes retries safe: a replay
     * returns the same generation and is never billed twice.
     */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        return $this->send(fn () => $this->http()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('/generations', $params));
    }

    public function getGeneration(string $id): array
    {
        return $this->send(fn () => $this->http()->get('/generations/'.$id));
    }

    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn () => $this->http()->get('/usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            // Unknown whether the request reached Pixelforge: retry with the same idempotency key.
            throw new PixelforgeException('Could not reach Pixelforge: '.$e->getMessage(), 0, 'connection_error', 2);
        }

        if ($response->successful()) {
            return $response->json();
        }

        $error = $response->json('error') ?? [];

        throw new PixelforgeException(
            $error['message'] ?? 'Pixelforge returned HTTP '.$response->status(),
            $response->status(),
            $error['code'] ?? null,
            $response->header('Retry-After') !== '' ? (int) $response->header('Retry-After') : null,
        );
    }
}
