<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Services\GenerationService;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    public function index(Request $request, PixelforgeClient $client): Response
    {
        $user = $request->user();

        $generations = $user->generations()->latest('id')->limit(50)->get()
            ->map(fn (Generation $g) => [
                'id' => $g->id,
                'status' => $g->status,
                'prompt' => $g->prompt,
                'size' => $g->size,
                'quality' => $g->quality,
                'reference_images' => $g->reference_images,
                'estimated_price' => Money::format($g->estimated_price_nano),
                'max_price' => Money::format($g->max_price_nano),
                'price' => $g->price_nano !== null ? Money::format($g->price_nano) : null,
                'usage' => $g->usage,
                'image_url' => $g->image_url,
                'image_expired' => $g->image_url_expires_at?->isPast() ?? false,
                'error' => $g->error_message,
                'created_at' => $g->created_at->toIso8601String(),
                'completed_at' => $g->provider_completed_at?->toIso8601String(),
            ]);

        return Inertia::render('Generations', [
            'generations' => $generations,
            'balance' => Money::format($user->balanceNano()),
            'balance_nano' => (string) $user->balanceNano(),
            // Live pricing so the page can estimate as the user types; the server recomputes on submit.
            'pricing' => $client->pricing(),
            'markup_percent' => (int) config('services.pixelforge.markup_percent'),
            'options' => ['sizes' => self::SIZES, 'qualities' => self::QUALITIES],
        ]);
    }

    public function store(Request $request, GenerationService $service): RedirectResponse
    {
        $data = $request->validate([
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::in(self::SIZES)],
            'quality' => ['required', Rule::in(self::QUALITIES)],
            'reference_images' => ['array', 'max:4'],
            'reference_images.*' => ['url:http,https', 'max:2048'],
        ]);
        $data['reference_images'] = array_values(array_filter($data['reference_images'] ?? []));

        $service->create($request->user(), $data);

        return to_route('generations.index')->with('success', 'Sent to Pixelforge. It usually takes 10 to 40 seconds.');
    }
}
