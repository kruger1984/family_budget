<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    // Do not use WithoutModelEvents: account balances are calculated by TransactionObserver.

    public function run(string $email = DemoFamilySeeder::DEFAULT_EMAIL): void
    {
        $this->call(CategorySeeder::class);
        $this->callWith(DemoFamilySeeder::class, ['email' => $email]);
    }
}
