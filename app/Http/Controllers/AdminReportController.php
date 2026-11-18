<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operators' report, per UTC day and per user: what users were charged, what
 * Pixelforge charged us, and the profit. Days follow Pixelforge's rule: a
 * generation counts on the UTC day it completed, so our provider cost per day
 * can be checked line by line against GET /v1/usage for this app's API key.
 */
class AdminReportController extends Controller
{
    public function __invoke(Request $request, PixelforgeClient $client): Response
    {
        $end = Carbon::parse($request->query('end', now('UTC')->toDateString()), 'UTC')->startOfDay();
        $start = Carbon::parse($request->query('start', $end->copy()->subDays(13)->toDateString()), 'UTC')->startOfDay();
        if ($start->gt($end) || $start->diffInDays($end) > 91) {
            $start = $end->copy()->subDays(13);
        }

        $rows = Generation::query()
            ->with('user:id,name,email')
            ->where('status', 'succeeded')
            ->whereBetween('provider_completed_at', [$start, $end->copy()->endOfDay()])
            ->get();

        $days = [];
        for ($d = $start->copy(); $d->lte($end); $d = $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'generations' => 0, 'charged' => 0, 'cost' => 0, 'users' => []];
        }

        foreach ($rows as $g) {
            $date = $g->provider_completed_at->copy()->utc()->toDateString();
            $day = &$days[$date];
            $day['generations']++;
            $day['charged'] += $g->price_nano;
            $day['cost'] += $g->provider_cost_nano;
            $user = &$day['users'][$g->user_id];
            $user ??= ['name' => $g->user->name, 'email' => $g->user->email, 'generations' => 0, 'charged' => 0, 'cost' => 0];
            $user['generations']++;
            $user['charged'] += $g->price_nano;
            $user['cost'] += $g->provider_cost_nano;
            unset($day, $user);
        }

        $reported = [];
        $usageError = null;
        try {
            foreach ($client->usage($start->toDateString(), $end->toDateString())['data'] as $row) {
                $reported[$row['date']] = ['generations' => $row['generations'], 'cost' => Money::usdToNano($row['cost_usd'])];
            }
        } catch (PixelforgeException $e) {
            $usageError = 'Could not load Pixelforge usage: '.$e->getMessage();
        }

        $totals = ['generations' => 0, 'charged' => 0, 'cost' => 0, 'reported' => 0];
        $out = [];
        foreach (array_reverse($days) as $date => $day) {
            $rep = $reported[$date] ?? null;
            $totals['generations'] += $day['generations'];
            $totals['charged'] += $day['charged'];
            $totals['cost'] += $day['cost'];
            $totals['reported'] += $rep['cost'] ?? 0;

            $out[] = [
                'date' => $date,
                'generations' => $day['generations'],
                'charged' => Money::format($day['charged']),
                'cost' => Money::nanoToUsd($day['cost']),
                'profit' => Money::format($day['charged'] - $day['cost']),
                'reported_cost' => $rep ? Money::nanoToUsd($rep['cost']) : null,
                'reported_generations' => $rep['generations'] ?? null,
                'matches' => $rep ? $rep['cost'] === $day['cost'] && $rep['generations'] === $day['generations'] : null,
                'users' => array_values(array_map(fn ($u) => [
                    ...$u,
                    'charged' => Money::format($u['charged']),
                    'cost' => Money::nanoToUsd($u['cost']),
                    'profit' => Money::format($u['charged'] - $u['cost']),
                ], $day['users'])),
            ];
        }

        return Inertia::render('admin/Report', [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'days' => $out,
            'totals' => [
                'generations' => $totals['generations'],
                'charged' => Money::format($totals['charged']),
                'cost' => Money::nanoToUsd($totals['cost']),
                'reported_cost' => $usageError ? null : Money::nanoToUsd($totals['reported']),
                'profit' => Money::format($totals['charged'] - $totals['cost']),
                'matches' => $usageError ? null : $totals['reported'] === $totals['cost'],
            ],
            'usage_error' => $usageError,
        ]);
    }
}
