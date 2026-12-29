<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;
use Livewire\Livewire;

it('uses the current time as the default transaction date', function (): void {
    $this->travelTo('2026-04-01 12:00:00');
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $this->actingAs($user);

    Livewire::test(ListTransactions::class)
        ->callAction('expense', data: [
            'user_id' => $user->id,
            'account_id' => $account->id,
            'amount' => 10,
            'currency' => Currency::UAH->value,
            'category_id' => Category::factory()->create()->id,
        ])
        ->assertHasNoActionErrors();

    expect(Transaction::query()->sole())
        ->type->toBe(TransactionType::Expense)
        ->occurred_at->toDateTimeString()->toBe('2026-04-01 12:00:00');
});

it('creates a transfer with a date entered in Kyiv time', function (): void {
    $this->travelTo('2026-04-01 12:00:00');
    $user = User::factory()->create(['is_admin' => true]);
    [$source, $target] = Account::factory()->count(2)->create([
        'user_id' => $user->id,
        'family_id' => null,
        'currency' => Currency::UAH,
        'balance' => new Money(5000, Currency::UAH),
    ]);
    $this->actingAs($user);

    Livewire::test(ListTransactions::class)
        ->callAction('transfer', data: [
            'user_id' => $user->id,
            'account_id' => $source->id,
            'amount' => 10,
            'currency' => Currency::UAH->value,
            'occurred_at' => '2026-03-10 10:00:00',
            'target_account_id' => $target->id,
            'target_amount' => 10,
            'target_currency' => Currency::UAH->value,
        ])
        ->assertHasNoActionErrors();

    expect(Transaction::query()->sole())
        ->type->toBe(TransactionType::Transfer)
        ->occurred_at->toDateTimeString()->toBe('2026-03-10 08:00:00')
        ->and($source->fresh()->balance->raw())->toBe(4000)
        ->and($target->fresh()->balance->raw())->toBe(6000);
});
