<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\RelationManagers\TransactionsRelationManager;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;
use Livewire\Livewire;

it('creates an expense transaction from the account relation manager', function (): void {
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'family_id' => null,
        'currency' => Currency::UAH,
        'balance' => new Money(5000, Currency::UAH),
    ]);
    $category = Category::factory()->create([
        'family_id' => null,
        'parent_id' => null,
    ]);

    $this->actingAs($user);

    Livewire::test(TransactionsRelationManager::class, [
        'ownerRecord' => $account,
        'pageClass' => EditAccount::class,
    ])
        ->callTableAction('expense', data: [
            'user_id' => $user->id,
            'account_id' => $account->id,
            'amount' => 10.00,
            'currency' => Currency::UAH->value,
            'category_id' => $category->id,
            'description' => 'Groceries',
        ])
        ->assertHasNoTableActionErrors()
        ->assertDispatched(EditAccount::BALANCE_CHANGED_EVENT);

    $this->assertDatabaseHas('transactions', [
        'account_id' => $account->id,
        'user_id' => $user->id,
        'type' => TransactionType::Expense->value,
        'amount' => 1000,
        'currency' => Currency::UAH->value,
        'category_id' => $category->id,
        'description' => 'Groceries',
    ]);

    expect($account->fresh()->balance->raw())->toBe(4000);
});

it('does not overwrite the balance changed by a transaction when the account form is saved', function (): void {
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => Currency::UAH,
        'balance' => new Money(5000, Currency::UAH),
    ]);

    $this->actingAs($user);

    $page = Livewire::test(EditAccount::class, ['record' => $account->id])
        ->fillForm(['name' => 'Renamed']);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $page->dispatch(EditAccount::BALANCE_CHANGED_EVENT)
        ->assertSchemaStateSet(['name' => 'Renamed', 'balance' => 40])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($account->fresh())
        ->name->toBe('Renamed')
        ->and($account->fresh()->balance->raw())->toBe(4000);
});

it('announces a balance change when a transaction is edited or deleted', function (string $action, array $data, int $expected): void {
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => Currency::UAH,
        'balance' => new Money(5000, Currency::UAH),
    ]);
    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user);

    Livewire::test(TransactionsRelationManager::class, [
        'ownerRecord' => $account,
        'pageClass' => EditAccount::class,
    ])
        ->callTableAction($action, $transaction, data: $data)
        ->assertHasNoTableActionErrors()
        ->assertDispatched(EditAccount::BALANCE_CHANGED_EVENT);

    expect($account->fresh()->balance->raw())->toBe($expected);
})->with([
    'edit' => ['edit', ['amount' => 20], 3000],
    'delete' => ['delete', [], 5000],
]);

it('saves the account balance only when it was edited', function (array $data, int $expected): void {
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => Currency::UAH,
        'balance' => new Money(5000, Currency::UAH),
    ]);

    $this->actingAs($user);

    $page = Livewire::test(EditAccount::class, ['record' => $account->id]);

    // Another tab or the API changes the balance while the form is open.
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $page->fillForm(['name' => 'Renamed', ...$data])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($account->fresh()->name)->toBe('Renamed')
        ->and($account->fresh()->balance->raw())->toBe($expected);
})->with([
    'untouched balance' => [[], 4000],
    'edited balance' => [['balance' => 70], 7000],
]);

it('saves the transaction date entered in Kyiv time and rejects a category of another type', function (): void {
    $this->travelTo('2026-04-01 12:00:00');
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $data = ['user_id' => $user->id, 'amount' => 10, 'occurred_at' => '2026-03-10 10:00:00'];

    $this->actingAs($user);

    $page = Livewire::test(TransactionsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditAccount::class]);

    $page->callTableAction('income', data: [...$data, 'category_id' => Category::factory()->create()->id])
        ->assertHasTableActionErrors(['category_id']);

    $this->assertDatabaseCount('transactions', 0);

    Livewire::test(TransactionsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditAccount::class])
        ->callTableAction('income', data: [...$data, 'category_id' => Category::factory()->income()->create()->id])
        ->assertHasNoTableActionErrors();

    $transaction = Transaction::query()->sole();
    expect($transaction->occurred_at->toDateTimeString())->toBe('2026-03-10 08:00:00');

    Livewire::test(TransactionsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditAccount::class])
        ->callTableAction('edit', $transaction, data: ['occurred_at' => '2026-03-11 10:00:00'])
        ->assertHasNoTableActionErrors();
    expect($transaction->fresh()->occurred_at->toDateTimeString())->toBe('2026-03-11 08:00:00');
});

it('limits the transaction date to a day ahead in Kyiv time', function (?string $date, ?string $stored): void {
    // 00:30 on July 2 in Kyiv.
    $this->travelTo('2026-07-01 21:30:00');
    $user = User::factory()->create(['is_admin' => true]);
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $this->actingAs($user);

    $page = Livewire::test(TransactionsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditAccount::class])
        ->callTableAction('expense', data: [
            'user_id' => $user->id,
            'amount' => 10,
            'category_id' => Category::factory()->create()->id,
            ...($date ? ['occurred_at' => $date] : []),
        ]);

    if ($stored === null) {
        $page->assertHasTableActionErrors(['occurred_at']);
        $this->assertDatabaseCount('transactions', 0);

        return;
    }

    $page->assertHasNoTableActionErrors();
    expect(Transaction::query()->sole()->occurred_at->toDateTimeString())->toBe($stored);
})->with([
    'current time by default' => [null, '2026-07-01 21:30:00'],
    'end of today in Kyiv' => ['2026-07-02 23:00:00', '2026-07-02 20:00:00'],
    'more than a day ahead' => ['2026-07-03 00:31:00', null],
]);
