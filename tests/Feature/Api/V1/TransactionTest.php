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
