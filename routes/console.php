<?php

use App\Models\Generation;
use App\Models\User;
use App\Services\GenerationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('app:make-admin {email}', function (string $email) {
    $user = User::where('email', $email)->firstOrFail();
    $user->forceFill(['is_admin' => true])->save();
    $this->info("{$user->email} is now an admin.");
})->purpose('Give a user access to the operators report');

// Safety net beside the per-generation poll job: re-check anything unfinished for over two minutes.
Artisan::command('generations:reconcile', function (GenerationService $service) {
    Generation::whereIn('status', ['queued', 'processing'])
        ->whereNotNull('pixelforge_id')
        ->where('updated_at', '<', now()->subMinutes(2))
        ->each(fn (Generation $g) => $service->schedulePoll($g, 0));
})->purpose('Poll Pixelforge for generations whose webhooks may have been lost');

Schedule::command('generations:reconcile')->everyFiveMinutes()->withoutOverlapping();
