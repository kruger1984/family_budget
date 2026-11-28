<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\RelationManagers\TransactionsRelationManager;
use App\Models\Account;
use App\Models\Category;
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
        ->assertHasNoTableActionErrors();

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
