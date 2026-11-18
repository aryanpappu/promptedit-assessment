<?php

namespace App\Http\Controllers;

use App\Models\WebhookEvent;
use App\Services\GenerationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PixelforgeWebhookController
{
    public function __invoke(Request $request, GenerationService $service): Response
    {
        $payload = $request->getContent();

        if (! $this->validSignature($payload, (string) $request->header('Pixelforge-Signature'))) {
            return response('Invalid signature', 400);
        }

        $event = json_decode($payload, true);
        if (! is_array($event) || empty($event['id'])) {
            return response('Invalid payload', 400);
        }

        try {
            // Record the event and apply it in one transaction: if applying fails we answer 500,
            // nothing is stored, and Pixelforge retries. If it succeeds, the unique event_id
            // makes every redelivery of the same event a no-op.
            DB::transaction(function () use ($event, $service) {
                WebhookEvent::create([
                    'event_id' => $event['id'],
                    'type' => $event['type'] ?? 'unknown',
                    'pixelforge_id' => $event['data']['object']['id'] ?? null,
                    'payload' => $event,
                ]);

                if (str_starts_with($event['type'] ?? '', 'generation.')) {
                    $service->applyRemote($event['data']['object']);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Duplicate delivery of an event we already processed.
        }

        return response()->noContent();
    }

    /** Pixelforge-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "t.body">. Constant-time compare, 5-minute window. */
    private function validSignature(string $payload, string $header): bool
    {
        $secret = (string) config('services.pixelforge.webhook_secret');
        if ($secret === '' || $header === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key][] = $value;
        }

        $timestamp = (int) ($parts['t'][0] ?? 0);
        if ($timestamp === 0 || abs(time() - $timestamp) > (int) config('services.pixelforge.signature_tolerance', 300)) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($parts['v1'] ?? [] as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
