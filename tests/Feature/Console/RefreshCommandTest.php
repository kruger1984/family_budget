<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    // The real command commits the transaction that RefreshDatabase relies on.
    $this->migrateFresh = new class extends Command
    {
        public int $calls = 0;

        protected $signature = 'migrate:fresh';

        public function handle(): int
        {
            $this->calls++;

            return self::SUCCESS;
        }
    };

    $this->app->make(Kernel::class)->registerCommand($this->migrateFresh);
});

it('creates only what was requested', function (bool $withDemoData, bool $withToken): void {
    $command = $this->artisan('budget:refresh')
        ->expectsConfirmation('Create demo data?', $withDemoData ? 'yes' : 'no')
        ->expectsConfirmation('Create an API token for the app?', $withToken ? 'yes' : 'no');

    if ($withDemoData || $withToken) {
        $command->expectsQuestion('User email', 'me@example.com');
    }

    $command->assertSuccessful()->run();

    $user = User::query()->firstWhere('email', 'me@example.com');

    expect($this->migrateFresh->calls)->toBe(1)
        ->and(User::query()->where('is_admin', true)->pluck('email')->all())->toBe(['admin@example.com'])
        ->and(Category::query()->whereNull('family_id')->exists())->toBeTrue()
        ->and($user !== null)->toBe($withDemoData || $withToken)
        ->and($user?->families()->count() ?? 0)->toBe($withDemoData ? 3 : 0)
        ->and(Family::query()->exists())->toBe($withDemoData)
        ->and(Transaction::query()->exists())->toBe($withDemoData)
        ->and(PersonalAccessToken::query()->count())->toBe($withToken ? 1 : 0);
})->with([
    'demo data and token' => [true, true],
    'demo data only' => [true, false],
    'token only' => [false, true],
    'admin only' => [false, false],
]);

it('prints a token that authenticates the user', function (): void {
    Str::createRandomStringsUsing(fn (int $length): string => str_repeat('a', $length));
    $secret = str_repeat('a', 40);

    try {
        $this->artisan('budget:refresh')
            ->expectsConfirmation('Create demo data?', 'no')
            ->expectsConfirmation('Create an API token for the app?', 'yes')
            ->expectsQuestion('User email', 'me@example.com')
            ->expectsOutputToContain($plainTextToken = $secret.hash('crc32b', $secret))
            ->assertSuccessful()
            ->run();
    } finally {
        Str::createRandomStringsNormally();
    }

    $this->withToken($plainTextToken)
        ->getJson('/api/auth/me')
        ->assertSuccessful()
        ->assertJsonPath('data.email', 'me@example.com');
});

it('creates demo data without a token when it runs without interaction', function (): void {
    $this->withoutMockingConsoleOutput()->artisan('budget:refresh', ['--no-interaction' => true]);

    expect(Artisan::output())->toContain('dev@example.com')
        ->and(Transaction::query()->exists())->toBeTrue()
        ->and(PersonalAccessToken::query()->exists())->toBeFalse();
});

it('does not touch the database when the email is not allowed', function (string $email): void {
    $this->artisan('budget:refresh')
        ->expectsConfirmation('Create demo data?', 'no')
        ->expectsConfirmation('Create an API token for the app?', 'yes')
        ->expectsQuestion('User email', $email)
        ->assertFailed();

    expect($this->migrateFresh->calls)->toBe(0)
        ->and(User::query()->exists())->toBeFalse();
})->with(['not-an-email', 'admin@example.com', 'ADMIN@example.com']);

it('refuses to run in production', function (): void {
    $this->app['env'] = 'production';

    $this->artisan('budget:refresh')->assertFailed();

    expect($this->migrateFresh->calls)->toBe(0);
});
