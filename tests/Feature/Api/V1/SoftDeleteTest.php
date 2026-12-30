<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ValueObjects\Money;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->family = Family::factory()->create(['owner_id' => $this->user->id]);
    $this->actingAs($this->user, 'sanctum')->withHeader('X-Family-Id', (string) $this->family->id);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'currency' => Currency::UAH]);
    $this->expense = [
        'account_id' => $this->account->id,
        'amount' => 1000,
        'currency' => Currency::UAH->value,
        'type' => TransactionType::Expense->value,
    ];
});

it('keeps showing a deleted category in its transactions but not in the list', function (): void {
    $parent = Category::factory()->create(['family_id' => $this->family->id, 'color' => '#112233']);
    $category = Category::factory()->create(['family_id' => $this->family->id, 'parent_id' => $parent->id, 'color' => null]);
    $this->postJson('/api/v1/transactions', [...$this->expense, 'category_id' => $category->id])->assertCreated();

    $this->deleteJson("/api/v1/categories/{$parent->id}")->assertNoContent();

    $this->getJson('/api/v1/categories')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/categories/{$category->id}")->assertNotFound();
    $this->getJson('/api/v1/transactions')
        ->assertOk()
        ->assertJsonPath('data.0.category.name', $category->name)
        ->assertJsonPath('data.0.category.color', '#112233');
    expect($this->account->fresh()->balance->raw())->toBe(-1000);
});

it('does not allow choosing a deleted category but lets a transaction keep it', function (): void {
    $category = Category::factory()->create();
    $otherDeleted = Category::factory()->create();
    $id = $this->postJson('/api/v1/transactions', [...$this->expense, 'category_id' => $category->id])->json('data.id');
    $category->delete();
    $otherDeleted->delete();

    $this->postJson('/api/v1/transactions', [...$this->expense, 'category_id' => $category->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
    $this->putJson("/api/v1/transactions/{$id}", [...$this->expense, 'category_id' => $otherDeleted->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
    $this->putJson("/api/v1/transactions/{$id}", [...$this->expense, 'category_id' => $category->id, 'amount' => 1500])
        ->assertOk();
    $this->putJson("/api/v1/transactions/{$id}", [...$this->expense, 'type' => TransactionType::Income->value])
        ->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
});

it('does not allow a deleted category as a parent', function (): void {
    $parent = Category::factory()->create(['family_id' => $this->family->id]);
    $category = Category::factory()->create(['family_id' => $this->family->id]);
    $parent->delete();

    $payload = ['name' => 'Fuel', 'parent_id' => $parent->id];

    $this->postJson('/api/v1/categories', $payload)->assertJsonValidationErrors(['parent_id']);
    $this->putJson("/api/v1/categories/{$category->id}", $payload)->assertJsonValidationErrors(['parent_id']);
});

it('hides transactions of a deleted account until it is restored', function (): void {
    $this->postJson('/api/v1/transactions', $this->expense)->assertCreated();

    $this->deleteJson("/api/v1/accounts/{$this->account->id}")->assertNoContent();

    $this->getJson('/api/v1/accounts')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/transactions')->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/transactions', $this->expense)->assertJsonValidationErrors(['account_id']);

    Account::withTrashed()->find($this->account->id)->restore();

    $this->getJson('/api/v1/transactions')->assertJsonCount(1, 'data');
    expect($this->account->fresh()->balance->raw())->toBe(-1000);
});

it('keeps both balances correct when a transfer to a deleted account changes', function (): void {
    $target = Account::factory()->create(['user_id' => $this->user->id, 'currency' => Currency::UAH]);
    $transfer = [
        ...$this->expense,
        'type' => TransactionType::Transfer->value,
        'target_account_id' => $target->id,
        'target_amount' => 1000,
        'target_currency' => Currency::UAH->value,
    ];
    $id = $this->postJson('/api/v1/transactions', $transfer)->assertCreated()->json('data.id');
    $target->delete();

    $this->getJson('/api/v1/transactions')->assertJsonCount(1, 'data');
    $this->putJson("/api/v1/transactions/{$id}", [...$transfer, 'target_currency' => Currency::USD->value])
        ->assertJsonValidationErrors(['target_currency']);
    $this->putJson("/api/v1/transactions/{$id}", [...$transfer, 'amount' => 700, 'target_amount' => 700])->assertOk();

    expect($this->account->fresh()->balance->raw())->toBe(-700)
        ->and($target->fresh()->balance->raw())->toBe(700);

    $this->deleteJson("/api/v1/transactions/{$id}")->assertNoContent();

    expect($this->account->fresh()->balance->raw())->toBe(0)
        ->and($target->fresh()->balance->raw())->toBe(0);
});

it('does not let a user change the balance of a deleted account they cannot access', function (): void {
    $foreign = Account::factory()->create(['currency' => Currency::UAH]);
    $transfer = Transaction::factory()->transfer()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'target_account_id' => $foreign->id,
        'amount' => new Money(1000, Currency::UAH),
        'currency' => Currency::UAH,
        'target_amount' => 1000,
    ]);
    $balance = $foreign->fresh()->balance->raw();
    $foreign->delete();

    $this->deleteJson("/api/v1/transactions/{$transfer->id}")->assertForbidden();

    expect($foreign->fresh()->balance->raw())->toBe($balance);
});

it('closes access to a deleted family and returns it after restoration', function (): void {
    $account = Account::factory()->create(['user_id' => null, 'family_id' => $this->family->id, 'currency' => Currency::UAH]);
    $category = Category::factory()->create(['family_id' => $this->family->id]);
    $this->postJson('/api/v1/transactions', [...$this->expense, 'account_id' => $account->id])->assertCreated();

    $this->deleteJson("/api/v1/families/{$this->family->id}")->assertNoContent();

    $this->getJson('/api/v1/transactions')->assertForbidden();
    $this->flushHeaders();
    $this->getJson('/api/v1/families')->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/accounts/{$account->id}")->assertForbidden();
    $this->getJson("/api/v1/categories/{$category->id}")->assertForbidden();
    $this->getJson('/api/v1/transactions')->assertJsonCount(0, 'data');

    Family::withTrashed()->find($this->family->id)->restore();

    $this->getJson("/api/v1/accounts/{$account->id}")->assertOk();
    $this->withHeader('X-Family-Id', (string) $this->family->id)
        ->getJson('/api/v1/transactions')->assertJsonCount(1, 'data');
});

it('rejects invitations to a deleted family', function (): void {
    $invitation = $this->family->invitations()->create(['code' => 'DELETED', 'expires_at' => now()->addDay()]);
    $this->family->delete();
    $this->flushHeaders();

    $this->deleteJson("/api/v1/family-invitations/{$invitation->id}")->assertNotFound();
    $this->actingAs(User::factory()->create(), 'sanctum')
        ->postJson('/api/v1/families/join', ['code' => 'DELETED'])->assertGone();
});

it('keeps the balance of a live account when the sender of a transfer is deleted', function (): void {
    $sender = Account::factory()->create(['user_id' => $this->user->id, 'currency' => Currency::UAH]);
    $id = $this->postJson('/api/v1/transactions', [
        ...$this->expense,
        'account_id' => $sender->id,
        'type' => TransactionType::Transfer->value,
        'target_account_id' => $this->account->id,
        'target_amount' => 1000,
        'target_currency' => Currency::UAH->value,
    ])->assertCreated()->json('data.id');

    $sender->delete();

    $this->getJson('/api/v1/transactions')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    expect($this->account->fresh()->balance->raw())->toBe(1000);
});

it('does not allow moving a transaction to another deleted account', function (): void {
    $id = $this->postJson('/api/v1/transactions', $this->expense)->assertCreated()->json('data.id');
    $deleted = Account::factory()->create(['user_id' => $this->user->id, 'currency' => Currency::UAH]);
    $deleted->delete();

    $this->putJson("/api/v1/transactions/{$id}", [...$this->expense, 'account_id' => $deleted->id])
        ->assertJsonValidationErrors(['account_id']);
});

it('lets a personal transaction keep the category of a deleted family', function (): void {
    [$category, $otherCategory] = Category::factory()->count(2)
        ->sequence(['name' => 'Fuel'], ['name' => 'Taxi'])
        ->create(['family_id' => $this->family->id]);
    $payload = [...$this->expense, 'category_id' => $category->id];
    $id = $this->postJson('/api/v1/transactions', $payload)->assertCreated()->json('data.id');
    $this->family->delete();
    $this->flushHeaders();

    $this->putJson("/api/v1/transactions/{$id}", [...$payload, 'amount' => 1500])->assertOk();
    $this->putJson("/api/v1/transactions/{$id}", [...$payload, 'category_id' => $otherCategory->id])
        ->assertJsonValidationErrors(['category_id']);
});

it('does not let family members use transactions of a deleted family', function (): void {
    $member = User::factory()->create();
    $this->family->members()->attach($member->id, ['role' => Role::Member]);
    $account = Account::factory()->create(['user_id' => null, 'family_id' => $this->family->id, 'currency' => Currency::UAH]);
    $payload = [...$this->expense, 'account_id' => $account->id];
    $id = $this->postJson('/api/v1/transactions', $payload)->assertCreated()->json('data.id');
    $this->family->delete();
    $this->flushHeaders();

    // The author still sees the transaction itself, but cannot change the balance of the family account.
    $this->getJson("/api/v1/transactions/{$id}")->assertOk();
    $this->putJson("/api/v1/transactions/{$id}", $payload)->assertForbidden();
    $this->deleteJson("/api/v1/transactions/{$id}")->assertForbidden();

    $this->actingAs($member, 'sanctum');
    $this->getJson("/api/v1/transactions/{$id}")->assertForbidden();
    $this->putJson("/api/v1/transactions/{$id}", $payload)->assertForbidden();
    $this->deleteJson("/api/v1/transactions/{$id}")->assertForbidden();

    expect($account->fresh()->balance->raw())->toBe(-1000);
});
