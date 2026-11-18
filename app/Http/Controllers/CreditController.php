<?php

namespace App\Http\Controllers;

use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Fake purchase for the demo: no payment provider, credits are just added to the ledger. */
class CreditController extends Controller
{
    public const PACK_NANO = 5 * Money::NANO_PER_USD;

    public function store(Request $request): RedirectResponse
    {
        $request->user()->creditTransactions()->create([
            'type' => 'purchase',
            'amount_nano' => self::PACK_NANO,
            'description' => 'Bought credits (demo, no payment)',
        ]);

        return back()->with('success', 'Added '.Money::format(self::PACK_NANO).' of credits.');
    }
}
