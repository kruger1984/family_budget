<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Erases users deleted more than User::DAYS_UNTIL_ERASED days ago.
Schedule::command('model:prune', ['--model' => [User::class]])->daily();
