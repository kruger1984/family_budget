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
        ->getJson('/api/transactions');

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
        ->postJson('/api/transactions', [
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
    $account = Account::factory()->create(['user_id' => $user->id, 'family_id' => null]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'type' => TransactionType::Expense,
        'currency' => Currency::UAH,
        'amount' => new Money(50000, Currency::UAH),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/transactions/{$transaction->id}", [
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
        ->postJson('/api/transactions', [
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
        ->deleteJson("/api/transactions/$transaction->id");

    $response->assertNoContent();

    $this->assertDatabaseMissing('transactions', [
        'id' => $transaction->id,
    ]);
});

it('cannot create a transaction with a parent category', function (): void {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);
    $family = Family::factory()->create(['owner_id' => $user->id]);

    $parentCategory = Category::factory()->create([
        'name' => 'Parent',
    ]);

    Category::factory()->create(['name' => 'Child', 'parent_id' => $parentCategory->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->postJson('/api/transactions', [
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
    $account = Account::factory()->create(['user_id' => $user->id]);
    $parentCategory = Category::factory()->create();
    $subcategory = Category::factory()->create(['parent_id' => $parentCategory->id]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/transactions', [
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
    $account = Account::factory()->create(['user_id' => $user->id]);
    $category = Category::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/transactions', [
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
        ->postJson('/api/transactions', [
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
        ->postJson('/api/transactions', [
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
        ->putJson("/api/transactions/{$transaction->id}", [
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
        ->putJson("/api/transactions/{$transaction->id}", [
            'account_id' => $familyAccount->id,
            'type' => TransactionType::Transfer->value,
            'amount' => 1000,
            'currency' => Currency::UAH->value,
            'target_amount' => 999999,
            'target_currency' => Currency::UAH->value,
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
        ->putJson("/api/transactions/{$transaction->id}", [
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
        ->putJson("/api/transactions/{$transaction->id}", [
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
