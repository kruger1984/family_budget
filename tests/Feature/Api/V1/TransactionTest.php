<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;

it('lists only transactions from active family context and personal accounts', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $familyAccount = Account::factory()->create(['family_id' => $family->id]);
    $familyTransaction = Transaction::factory()->create(['account_id' => $familyAccount->id]);

    $personalAccount = Account::factory()->create(['user_id' => $user->id, 'family_id' => null]);
    $personalTransaction = Transaction::factory()->create(['account_id' => $personalAccount->id]);

    $otherTransaction = Transaction::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->getJson('/api/v1/transactions');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $familyTransaction->id])
        ->assertJsonFragment(['id' => $personalTransaction->id])
        ->assertJsonMissing(['id' => $otherTransaction->id]);
});

it('creates an expense transaction via API', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'family_id' => null,
        'currency' => Currency::UAH,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'amount' => 100050,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.type', TransactionType::Expense->value);

    $this->assertDatabaseHas('transactions', [
        'account_id' => $account->id,
        'user_id' => $user->id,
        'amount' => 100050,
    ]);
});

it('updates transaction amount via API', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'type' => TransactionType::Expense,
        'currency' => Currency::UAH,
        'amount' => new Money(50000, Currency::UAH),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $account->id,
            'type' => TransactionType::Expense->value,
            'currency' => Currency::UAH->value,
            'amount' => 80000,
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseHas('transactions', [
        'id' => $transaction->id,
        'amount' => 80000,
    ]);
});

it('forbids creating transaction for an account from another family', function (): void {
    $user = User::factory()->create();

    $otherAccount = Account::factory()->create([
        'currency' => Currency::UAH,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $otherAccount->id,
            'type' => TransactionType::Expense->value,
            'currency' => Currency::UAH->value,
            'amount' => 100,
        ]);

    $response->assertForbidden();
});

it('deletes transaction via API', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/transactions/$transaction->id");

    $response->assertNoContent();

    $this->assertDatabaseMissing('transactions', [
        'id' => $transaction->id,
    ]);
});

it('cannot create a transaction with a parent category', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $family = Family::factory()->create(['owner_id' => $user->id]);

    $parentCategory = Category::factory()->create([
        'name' => 'Parent',
    ]);

    Category::factory()->create(['name' => 'Child', 'parent_id' => $parentCategory->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'category_id' => $parentCategory->id,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['category_id']);
});

it('creates a transaction with a subcategory', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $parentCategory = Category::factory()->create();
    $subcategory = Category::factory()->create(['parent_id' => $parentCategory->id]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'category_id' => $subcategory->id,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
        ])
        ->assertCreated()
        ->assertJsonPath('data.category_id', $subcategory->id);
});

it('creates a transaction with a root category without children', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $category = Category::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'category_id' => $category->id,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
        ])
        ->assertCreated()
        ->assertJsonPath('data.category_id', $category->id);
});

it('forbids creating a transfer to an account of another user', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $foreignAccount = Account::factory()->create(['currency' => Currency::UAH]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'target_account_id' => $foreignAccount->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'target_amount' => 1000,
            'target_currency' => Currency::UAH->value,
        ])
        ->assertForbidden();

    $this->assertDatabaseEmpty('transactions');
    expect($foreignAccount->fresh()->balance->raw())->toBe(0);
});

it('creates a transfer from a personal account to an account of own family', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $familyAccount = Account::factory()->create([
        'user_id' => null,
        'family_id' => $family->id,
        'currency' => Currency::UAH,
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'target_account_id' => $familyAccount->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'target_amount' => 1000,
            'target_currency' => Currency::UAH->value,
        ])
        ->assertCreated();

    expect($account->fresh()->balance->raw())->toBe(-1000)
        ->and($familyAccount->fresh()->balance->raw())->toBe(1000);
});

it('forbids moving a transfer to an account of another user', function (string $field): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $targetAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $foreignAccount = Account::factory()->create(['currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'target_account_id' => $targetAccount->id,
        'type' => TransactionType::Transfer,
        'amount' => new Money(1000, Currency::UAH),
        'target_amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $account->id,
            'target_account_id' => $targetAccount->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'target_amount' => 1000,
            'target_currency' => Currency::UAH->value,
            $field => $foreignAccount->id,
        ])
        ->assertForbidden();

    expect($transaction->fresh())
        ->account_id->toBe($account->id)
        ->target_account_id->toBe($targetAccount->id)
        ->and($foreignAccount->fresh()->balance->raw())->toBe(0);
})->with(['account_id', 'target_account_id']);

it('forbids a family member from changing a transfer to a personal account of another member', function (array $target): void {
    $author = User::factory()->create();
    $member = User::factory()->create();
    $family = Family::factory()->create();
    $family->members()->attach([$author->id, $member->id]);

    $familyAccount = Account::factory()->create([
        'user_id' => null,
        'family_id' => $family->id,
        'currency' => Currency::UAH,
    ]);
    $personalAccount = Account::factory()->create(['user_id' => $author->id, 'currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $author->id,
        'account_id' => $familyAccount->id,
        'target_account_id' => $personalAccount->id,
        'type' => TransactionType::Transfer,
        'amount' => new Money(1000, Currency::UAH),
        'target_amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($member, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $familyAccount->id,
            'type' => TransactionType::Expense->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            ...$target,
        ])
        ->assertForbidden();

    expect($personalAccount->fresh()->balance->raw())->toBe(1000)
        ->and($transaction->fresh()->target_account_id)->toBe($personalAccount->id);
})->with([
    'target account is omitted' => [[]],
    'target account is null' => [['target_account_id' => null]],
]);

it('forbids the author from moving a transaction out of an account they lost access to', function (): void {
    $user = User::factory()->create();
    $ownAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $familyAccount = Account::factory()->create([
        'user_id' => null,
        'family_id' => Family::factory()->create()->id,
        'currency' => Currency::UAH,
    ]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $familyAccount->id,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $ownAccount->id,
            'type' => TransactionType::Expense->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
        ])
        ->assertForbidden();

    expect($transaction->fresh()->account_id)->toBe($familyAccount->id);
});

it('updates a transfer between accessible accounts', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $targetAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'target_account_id' => $targetAccount->id,
        'type' => TransactionType::Transfer,
        'amount' => new Money(1000, Currency::UAH),
        'target_amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $account->id,
            'target_account_id' => $targetAccount->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 2000,
            'currency' => Currency::UAH->value,
            'target_amount' => 2000,
            'target_currency' => Currency::UAH->value,
        ])
        ->assertOk();

    expect($account->fresh()->balance->raw())->toBe(-2000)
        ->and($targetAccount->fresh()->balance->raw())->toBe(2000);
});

it('recalculates balances when the account and type are changed via API', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $newAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'type' => TransactionType::Expense,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $newAccount->id,
            'type' => TransactionType::Income->value,
            'amount' => 700,
            'currency' => Currency::UAH->value,
        ])
        ->assertOk();

    expect($account->fresh()->balance->raw())->toBe(0)
        ->and($newAccount->fresh()->balance->raw())->toBe(700);
});

it('requires recipient fields when a transaction is saved as a transfer', function (string $method): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->json($method, '/api/v1/transactions'.($method === 'PUT' ? "/{$transaction->id}" : ''), [
            'account_id' => $account->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['target_account_id', 'target_amount', 'target_currency']);

    $this->assertDatabaseCount('transactions', 1);
    expect($account->fresh()->balance->raw())->toBe(-1000);
})->with(['POST', 'PUT']);

it('returns accounts with current balances when a transfer is saved', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $targetAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $payload = [
        'account_id' => $account->id,
        'target_account_id' => $targetAccount->id,
        'type' => TransactionType::Transfer->value,
        'amount' => 1000,
        'currency' => Currency::UAH->value,
        'target_amount' => 1000,
        'target_currency' => Currency::UAH->value,
    ];

    $id = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', $payload)
        ->assertCreated()
        ->assertJsonPath('data.account.balance', -1000)
        ->assertJsonPath('data.target_account.balance', 1000)
        ->json('data.id');

    $this->putJson("/api/v1/transactions/{$id}", [...$payload, 'amount' => 700, 'target_amount' => 700])
        ->assertOk()
        ->assertJsonPath('data.account.balance', -700)
        ->assertJsonPath('data.target_account.balance', 700);
});

it('restores both balances when a transfer is deleted', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $targetAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::USD]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'target_account_id' => $targetAccount->id,
        'type' => TransactionType::Transfer,
        'amount' => new Money(4100, Currency::UAH),
        'target_amount' => new Money(100, Currency::USD),
    ]);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/transactions/{$transaction->id}")
        ->assertNoContent();

    expect($account->fresh()->balance->raw())->toBe(0)
        ->and($targetAccount->fresh()->balance->raw())->toBe(0);
});

it('forbids a family member from deleting a transfer to a personal account of another member', function (): void {
    $author = User::factory()->create();
    $member = User::factory()->create();
    $family = Family::factory()->create();
    $family->members()->attach([$author->id, $member->id]);

    $familyAccount = Account::factory()->create([
        'user_id' => null,
        'family_id' => $family->id,
        'currency' => Currency::UAH,
    ]);
    $personalAccount = Account::factory()->create(['user_id' => $author->id, 'currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $author->id,
        'account_id' => $familyAccount->id,
        'target_account_id' => $personalAccount->id,
        'type' => TransactionType::Transfer,
        'amount' => new Money(1000, Currency::UAH),
        'target_amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($member, 'sanctum')
        ->deleteJson("/api/v1/transactions/{$transaction->id}")
        ->assertForbidden();

    $this->assertModelExists($transaction);
    expect($personalAccount->fresh()->balance->raw())->toBe(1000);
});

it('forbids the author from deleting a transaction of an account they lost access to', function (): void {
    $user = User::factory()->create();
    $familyAccount = Account::factory()->create([
        'user_id' => null,
        'family_id' => Family::factory()->create()->id,
        'currency' => Currency::UAH,
    ]);
    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $familyAccount->id,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/transactions/{$transaction->id}")
        ->assertForbidden();

    $this->assertModelExists($transaction);
    expect($familyAccount->fresh()->balance->raw())->toBe(-1000);
});

it('does not save a transaction when the balance cannot be updated', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => Currency::UAH,
        'balance' => new Money(2147483647, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'type' => TransactionType::Income->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
        ])
        ->assertServerError();

    $this->assertDatabaseEmpty('transactions');
    expect($account->fresh()->balance->raw())->toBe(2147483647);
});

it('rejects invalid transfer values', function (array $values, string $field): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $targetAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::USD]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'target_account_id' => $targetAccount->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 4100,
            'currency' => Currency::UAH->value,
            'target_amount' => 100,
            'target_currency' => Currency::USD->value,
            ...$values,
        ])
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors([$field]);
})->with([
    'currency differs from account' => [['currency' => 'USD'], 'currency'],
    'target currency differs from target account' => [['target_currency' => 'UAH'], 'target_currency'],
    'amount does not fit the column' => [['amount' => 2147483648], 'amount'],
    'target amount does not fit the column' => [['target_amount' => 2147483648], 'target_amount'],
]);

it('clears recipient fields when a transfer becomes an expense', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $targetAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'target_account_id' => $targetAccount->id,
        'type' => TransactionType::Transfer,
        'amount' => new Money(1000, Currency::UAH),
        'target_amount' => new Money(1000, Currency::UAH),
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [
            'account_id' => $account->id,
            'type' => TransactionType::Expense->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
        ])
        ->assertOk();

    expect($transaction->fresh())
        ->target_account_id->toBeNull()
        ->target_amount->toBeNull()
        ->target_currency->toBeNull()
        ->and($account->fresh()->balance->raw())->toBe(-1000)
        ->and($targetAccount->fresh()->balance->raw())->toBe(0);
});

it('does not reveal the currency of an inaccessible account', function (string $field, string $currencyField): void {
    $user = User::factory()->create();
    $accounts = Account::factory()->count(2)->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $foreignAccount = Account::factory()->create(['currency' => Currency::USD]);

    foreach (Currency::cases() as $currency) {
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'account_id' => $accounts[0]->id,
                'target_account_id' => $accounts[1]->id,
                'type' => TransactionType::Transfer->value,
                'amount' => 1000,
                'currency' => Currency::UAH->value,
                'target_amount' => 1000,
                'target_currency' => Currency::UAH->value,
                $field => $foreignAccount->id,
                $currencyField => $currency->value,
            ])
            ->assertForbidden();
    }
})->with([
    'sender' => ['account_id', 'currency'],
    'recipient' => ['target_account_id', 'target_currency'],
]);

it('rejects a transfer to the same account when ids have different types', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'target_account_id' => (string) $account->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 100,
            'currency' => Currency::UAH->value,
            'target_amount' => 500,
            'target_currency' => Currency::UAH->value,
        ])
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['target_account_id']);

    expect($account->fresh()->balance->raw())->toBe(0);
});

it('keeps the transaction and balance when an update or delete fails', function (string $method): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => Currency::UAH]);
    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'type' => TransactionType::Expense,
        'amount' => new Money(1000, Currency::UAH),
    ]);

    // Reverting the expense fits the column only for the update, whose new income then overflows it.
    $balance = $method === 'PUT' ? 2147483647 - 1000 : 2147483647;
    $account->fresh()->update(['balance' => new Money($balance, Currency::UAH)]);

    $this->actingAs($user, 'sanctum')
        ->json($method, "/api/v1/transactions/{$transaction->id}", $method === 'PUT' ? [
            'account_id' => $account->id,
            'type' => TransactionType::Income->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
        ] : [])
        ->assertServerError();

    expect($transaction->fresh())
        ->not->toBeNull()
        ->type->toBe(TransactionType::Expense)
        ->and($account->fresh()->balance->raw())->toBe($balance);
})->with(['PUT', 'DELETE']);

it('returns the parent color for the subcategory of listed transactions', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null]);
    $parent = Category::factory()->create(['color' => '#112233']);

    foreach (range(1, 2) as $ignored) {
        Transaction::factory()->create([
            'account_id' => $account->id,
            'category_id' => Category::factory()->create(['parent_id' => $parent->id, 'color' => null])->id,
        ]);
    }

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/transactions')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.category.color', '#112233')
        ->assertJsonPath('data.1.category.color', '#112233');
});

it('stores the transaction date in UTC', function (string $sent, string $stored): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $payload = [
        'account_id' => $account->id,
        'amount' => 1000,
        'currency' => Currency::UAH->value,
        'type' => TransactionType::Expense->value,
    ];

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [...$payload, 'occurred_at' => $sent])
        ->assertCreated();
    $id = $response->json('data.id');

    $this->assertDatabaseHas('transactions', ['id' => $id, 'occurred_at' => $stored]);

    // The returned value can be sent back unchanged, and an omitted one keeps the date.
    $this->putJson("/api/v1/transactions/{$id}", [...$payload, 'occurred_at' => $response->json('data.occurred_at')])->assertOk();
    $this->putJson("/api/v1/transactions/{$id}", $payload)->assertOk();

    $this->assertDatabaseHas('transactions', ['id' => $id, 'occurred_at' => $stored]);
})->with([
    'offset' => ['2026-03-10T01:30:00+02:00', '2026-03-09 23:30:00'],
    'UTC' => ['2026-03-10T10:00:00Z', '2026-03-10 10:00:00'],
    'milliseconds' => ['2026-03-10T10:00:00.123Z', '2026-03-10 10:00:00'],
    'milliseconds and offset' => ['2026-03-10T10:00:00.123+02:00', '2026-03-10 08:00:00'],
]);

it('uses the current time when the transaction date is omitted', function (): void {
    $this->travelTo('2026-04-01 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
        ])
        ->assertCreated()
        ->assertJsonPath('data.occurred_at', '2026-04-01T12:00:00+00:00');
});

it('rejects an invalid transaction date', function (mixed $date): void {
    $this->travelTo('2026-04-01 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
            'occurred_at' => $date,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['occurred_at']);
})->with([
    'null' => [null],
    'no offset' => ['2026-03-10T10:00:00'],
    'garbage' => ['yesterday'],
    'array' => [['2026-03-10T10:00:00Z']],
    'more than a day ahead' => ['2026-04-02T12:00:01Z'],
    'more than a day ahead with milliseconds' => ['2026-04-03T12:00:00.000Z'],
]);

it('accepts a transaction date within a day ahead', function (): void {
    $this->travelTo('2026-04-01 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $account->id,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'type' => TransactionType::Expense->value,
            'occurred_at' => '2026-04-02T13:59:59+02:00',
        ])
        ->assertCreated();
});

it('does not change balances when only the transaction date is changed', function (): void {
    $user = User::factory()->create();
    [$source, $target] = Account::factory()->count(2)->create([
        'user_id' => $user->id,
        'family_id' => null,
        'currency' => Currency::UAH,
        'balance' => new Money(10000, Currency::UAH),
    ]);
    $transfer = Transaction::factory()->transfer()->create([
        'user_id' => $user->id,
        'account_id' => $source->id,
        'target_account_id' => $target->id,
        'amount' => new Money(1000, Currency::UAH),
        'currency' => Currency::UAH,
        'target_amount' => new Money(1000, Currency::UAH),
        'target_currency' => Currency::UAH,
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transfer->id}", [
            'account_id' => $source->id,
            'target_account_id' => $target->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'target_amount' => 1000,
            'target_currency' => Currency::UAH->value,
            'occurred_at' => '2026-01-05T10:00:00Z',
        ])
        ->assertOk()
        ->assertJsonPath('data.occurred_at', '2026-01-05T10:00:00+00:00');

    expect($source->fresh()->balance->raw())->toBe(9000)
        ->and($target->fresh()->balance->raw())->toBe(11000);
});

it('sorts and filters transactions by their date', function (array $query, array $expected): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null]);
    $dates = ['a' => '2026-03-10 10:00:00', 'b' => '2026-03-12 23:30:00', 'c' => '2026-03-11 00:00:00', 'd' => '2026-03-11 00:00:00'];
    $names = [];

    foreach ($dates as $name => $date) {
        $names[Transaction::factory()->create(['account_id' => $account->id, 'occurred_at' => $date])->id] = $name;
    }

    $data = $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/transactions?'.http_build_query($query))
        ->assertOk()
        ->json('data');

    expect(array_map(fn (array $item): string => $names[$item['id']], $data))->toBe($expected);
})->with([
    'newest first by default' => [[], ['b', 'd', 'c', 'a']],
    'ascending' => [['sort' => ['field' => 'occurred_at', 'order' => 'asc']], ['a', 'c', 'd', 'b']],
    'only from' => [['from' => '2026-03-11'], ['b', 'd', 'c']],
    'only to' => [['to' => '2026-03-11'], ['d', 'c', 'a']],
    'the whole last day' => [['from' => '2026-03-12', 'to' => '2026-03-12'], ['b']],
    'another offset, inclusive' => [['from' => '2026-03-11T02:00:00+02:00', 'to' => '2026-03-11T02:00:00+02:00'], ['d', 'c']],
    'unused filter.date_to does not fail' => [['filter' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-02']], ['b', 'd', 'c', 'a']],
]);

it('rejects a category of another type', function (TransactionType $type): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $matching = Category::factory()->create(['type' => $type->value]);
    $other = $type === TransactionType::Income ? Category::factory()->create() : Category::factory()->income()->create();
    $payload = ['account_id' => $account->id, 'amount' => 1000, 'currency' => Currency::UAH->value, 'type' => $type->value];

    $this->actingAs($user, 'sanctum');

    $id = $this->postJson('/api/v1/transactions', [...$payload, 'category_id' => $matching->id])->assertCreated()->json('data.id');

    $this->postJson('/api/v1/transactions', [...$payload, 'category_id' => $other->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['category_id']);
    $this->putJson("/api/v1/transactions/{$id}", [...$payload, 'category_id' => $other->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['category_id']);
})->with([TransactionType::Expense, TransactionType::Income]);

it('checks the current category when an update changes only the transaction type', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $transaction = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $account->id]);
    $payload = ['account_id' => $account->id, 'amount' => 1000, 'currency' => Currency::UAH->value, 'type' => TransactionType::Income->value];

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['category_id']);

    $this->putJson("/api/v1/transactions/{$transaction->id}", [...$payload, 'category_id' => null])->assertOk();

    $this->actingAs(User::factory()->create(), 'sanctum')
        ->putJson("/api/v1/transactions/{$transaction->id}", [...$payload, 'type' => TransactionType::Expense->value])
        ->assertForbidden();
});

it('does not reveal the category type of an inaccessible transaction or category', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $foreignTransaction = Transaction::factory()->create();
    $foreignCategory = Category::factory()->create(['family_id' => Family::factory()]);
    $payload = ['account_id' => $account->id, 'amount' => 1000, 'currency' => Currency::UAH->value, 'type' => TransactionType::Income->value];

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/transactions/{$foreignTransaction->id}", $payload)
        ->assertForbidden();

    $this->postJson('/api/v1/transactions', [...$payload, 'category_id' => $foreignCategory->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.category_id', ['The selected category does not belong to the current family.']);
});

it('clears the category of a transfer', function (): void {
    $user = User::factory()->create();
    [$source, $target] = Account::factory()->count(2)->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/transactions', [
            'account_id' => $source->id,
            'target_account_id' => $target->id,
            'category_id' => Category::factory()->create()->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'target_amount' => 1000,
            'target_currency' => Currency::UAH->value,
        ])
        ->assertCreated()
        ->assertJsonPath('data.category_id', null);
});

it('lists incoming transfers without revealing an inaccessible sender account', function (): void {
    $user = User::factory()->create();
    [$family, $otherFamily] = Family::factory()->count(2)->create();
    $user->families()->attach([$family->id, $otherFamily->id]);

    $recipient = Account::factory()->create(['family_id' => $family->id]);
    $ownAccount = Account::factory()->create(['user_id' => $user->id, 'family_id' => null]);
    $otherFamilyAccount = Account::factory()->create(['family_id' => $otherFamily->id]);
    $foreignAccount = Account::factory()->create(['family_id' => null]);

    $transferTo = fn (Account $from, Account $to): Transaction => Transaction::factory()->transfer()->create([
        'account_id' => $from->id,
        'target_account_id' => $to->id,
    ]);
    $own = $transferTo($ownAccount, $recipient);
    $fromOtherFamily = $transferTo($otherFamilyAccount, $recipient);
    $foreign = $transferTo($foreignAccount, $recipient);
    $foreignRecipient = Account::factory()->create(['family_id' => null]);
    $unrelated = $transferTo($foreignAccount, $foreignRecipient);
    $expense = Transaction::factory()->create(['account_id' => $ownAccount->id]);

    $this->actingAs($user, 'sanctum')->withHeader('X-Family-Id', (string) $family->id);

    $all = collect($this->getJson('/api/v1/transactions')->assertOk()->json('data'))->keyBy('id');

    expect($all->keys()->sort()->values()->all())->toBe([$own->id, $fromOtherFamily->id, $foreign->id, $expense->id])
        ->and($all[$own->id]['account']['id'])->toBe($ownAccount->id)
        ->and($all[$fromOtherFamily->id]['account']['id'])->toBe($otherFamilyAccount->id)
        ->and($all[$foreign->id])->toHaveKey('account', null)
        ->and($all[$foreign->id]['target_account_id'])->toBe($recipient->id)
        ->and($all)->not->toHaveKey($unrelated->id);

    $ids = fn (Account $account): array => collect($this->getJson("/api/v1/transactions?account={$account->id}")->assertOk()->json('data'))
        ->pluck('id')->sort()->values()->all();

    expect($ids($recipient))->toBe([$own->id, $fromOtherFamily->id, $foreign->id])
        ->and($ids($ownAccount))->toBe([$own->id, $expense->id])
        // Filtering by a foreign account shows only the transfer that is already visible.
        ->and($ids($foreignAccount))->toBe([$foreign->id])
        ->and($ids($foreignRecipient))->toBe([]);

    $this->getJson("/api/v1/transactions?account={$ownAccount->id}&type=transfer")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $own->id);
    $this->getJson('/api/v1/transactions?account=')->assertOk()->assertJsonCount(4, 'data');

    $this->deleteJson("/api/v1/transactions/{$foreign->id}")->assertForbidden();
});

it('shows but does not allow changing an incoming transfer to a personal account', function (): void {
    $user = User::factory()->create();
    $recipient = Account::factory()->create(['user_id' => $user->id, 'family_id' => null, 'currency' => Currency::UAH]);
    $sender = Account::factory()->create(['family_id' => null, 'currency' => Currency::UAH]);
    $transfer = Transaction::factory()->transfer()->create(['account_id' => $sender->id, 'target_account_id' => $recipient->id]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/transactions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $transfer->id)
        ->assertJsonPath('data.0.account', null);

    $this->putJson("/api/v1/transactions/{$transfer->id}", [
        'account_id' => $recipient->id,
        'amount' => 1000,
        'currency' => Currency::UAH->value,
        'type' => TransactionType::Expense->value,
    ])->assertForbidden();
});
