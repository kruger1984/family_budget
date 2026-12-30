<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoFamilySeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;

class RefreshCommand extends Command
{
    private const string ADMIN_EMAIL = 'admin@example.com';

    private const string PASSWORD = 'password';

    protected $signature = 'budget:refresh';

    protected $description = 'Recreate the database with an admin and, optionally, demo data and an API token';

    public function handle(DatabaseSeeder $databaseSeeder): int
    {
        if (app()->isProduction()) {
            $this->error('This command deletes all data and cannot be run in production.');

            return self::FAILURE;
        }

        $withDemoData = confirm('Create demo data?', default: true);
        $withToken = confirm('Create an API token for the app?', default: false);
        $email = $withDemoData || $withToken ? $this->askEmail() : null;

        Cache::flush();

        if ($this->call('migrate:fresh') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $credentials = [$this->createUser('Admin', self::ADMIN_EMAIL, isAdmin: true)];
        $user = null;

        if ($email !== null) {
            $user = $this->createUser('Developer', $email);
            $credentials[] = $user;
        }

        if ($withDemoData) {
            $this->info('Creating demo data...');
            $databaseSeeder->setContainer($this->laravel)->setCommand($this)->__invoke(['email' => $email]);
        } else {
            $this->call('db:seed', ['--class' => CategorySeeder::class]);
        }

        $this->table(
            ['Name', 'Email', 'Password'],
            array_map(fn (User $user): array => [$user->name, $user->email, self::PASSWORD], $credentials)
        );

        if ($withToken && $user instanceof User) {
            $this->info("API token for {$user->email}:");
            $this->line($user->createToken('mobile-app')->plainTextToken);
        }

        return self::SUCCESS;
    }

    /**
     * The admin bypasses all policies, so demo data and the token must belong to a regular user.
     */
    private function askEmail(): string
    {
        return text(
            'User email',
            default: DemoFamilySeeder::DEFAULT_EMAIL,
            required: true,
            validate: ['email' => 'lowercase|email|max:255|not_in:'.self::ADMIN_EMAIL],
        );
    }

    private function createUser(string $name, string $email, bool $isAdmin = false): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            'is_admin' => $isAdmin,
        ]);
    }
}
