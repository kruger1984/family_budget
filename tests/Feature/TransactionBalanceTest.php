<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;

it('recalculates balances when a transaction is updated', function (array $initial, array $changes, array $expected, bool $refetch): void {
    $user = User::factory()->create();
    $accounts = collect(['a', 'b', 'c'])->mapWithKeys(fn (string $name): array => [
        $name => Account::factory()->create([
            'user_id' => $user->id,
            'currency' => Currency::UAH,
            'balance' => new Money(10000, Currency::UAH),
        ]),
    ]);

    $toAttributes = function (array $values) use ($accounts): array {
        foreach (['account_id', 'target_account_id'] as $field) {
            if (isset($values[$field])) {
                $values[$field] = $accounts[$values[$field]]->id;
            }
        }

        foreach (['amount', 'target_amount'] as $field) {
            if (isset($values[$field])) {
                $values[$field] = new Money($values[$field], Currency::UAH);
            }
        }

        return $values;
    };

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        ...$toAttributes(['account_id' => 'a', 'amount' => 1000, ...$initial]),
    ]);

    if ($refetch) {
        $transaction = $transaction->fresh();
    }

    $transaction->update($toAttributes($changes));

    expect($accounts->map(fn (Account $account): int => $account->fresh()->balance->raw())->all())
        ->toBe(array_combine(['a', 'b', 'c'], $expected));
})->with([
    'expense moved to another account' => [
        ['type' => TransactionType::Expense],
        ['account_id' => 'b'],
        [10000, 9000, 10000],
    ],
    'income moved to another account' => [
        ['type' => TransactionType::Income],
        ['account_id' => 'b'],
        [10000, 11000, 10000],
    ],
    'expense to income' => [
        ['type' => TransactionType::Expense],
        ['type' => TransactionType::Income],
        [11000, 10000, 10000],
    ],
    'income to expense' => [
        ['type' => TransactionType::Income],
        ['type' => TransactionType::Expense],
        [9000, 10000, 10000],
    ],
    'expense to transfer' => [
        ['type' => TransactionType::Expense],
        ['type' => TransactionType::Transfer, 'target_account_id' => 'b', 'target_amount' => 500],
        [9000, 10500, 10000],
    ],
    'transfer to income without recipient' => [
        ['type' => TransactionType::Transfer, 'target_account_id' => 'b', 'target_amount' => 500],
        ['type' => TransactionType::Income, 'target_account_id' => null, 'target_amount' => null],
        [11000, 10000, 10000],
    ],
    'transfer to expense keeping recipient fields' => [
        ['type' => TransactionType::Transfer, 'target_account_id' => 'b', 'target_amount' => 500],
        ['type' => TransactionType::Expense],
        [9000, 10000, 10000],
    ],
    'transfer with another sender' => [
        ['type' => TransactionType::Transfer, 'target_account_id' => 'b', 'target_amount' => 500],
        ['account_id' => 'c'],
        [10000, 10500, 9000],
    ],
    'transfer with another recipient' => [
        ['type' => TransactionType::Transfer, 'target_account_id' => 'b', 'target_amount' => 500],
        ['target_account_id' => 'c'],
        [9000, 10000, 10500],
    ],
    'transfer with swapped accounts' => [
        ['type' => TransactionType::Transfer, 'target_account_id' => 'b', 'target_amount' => 500],
        ['account_id' => 'b', 'target_account_id' => 'a'],
        [10500, 9000, 10000],
    ],
    'account, type and amount at once' => [
        ['type' => TransactionType::Expense],
        ['account_id' => 'b', 'type' => TransactionType::Income, 'amount' => 700],
        [10000, 10700, 10000],
    ],
    'only description' => [
        ['type' => TransactionType::Expense],
        ['description' => 'Changed'],
        [9000, 10000, 10000],
    ],
])->with([
    'just created model' => [false],
    'refetched model' => [true],
]);
