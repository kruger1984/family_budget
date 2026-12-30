<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DatabaseSeeder;

it('does not duplicate default categories when seeded twice', function (): void {
    $this->seed(CategorySeeder::class);
    $count = Category::query()->count();

    $this->seed(CategorySeeder::class);

    expect($count)->toBeGreaterThan(0)
        ->and(Category::query()->count())->toBe($count)
        ->and(Category::query()->whereNull('icon')->exists())->toBeFalse();
});

it('seeds consistent demo data', function (): void {
    $openingBalances = [];
    Account::created(function (Account $account) use (&$openingBalances): void {
        $openingBalances[$account->id] = $account->balance->raw();
    });

    $this->seed(DatabaseSeeder::class);

    $user = User::query()->where('email', 'dev@example.com')->sole();
    $families = $user->families()->with(['members', 'accounts'])->get();

    expect($families->map(fn (Family $family): Role => $family->pivot->role)->all())
        ->toBe([Role::Owner, Role::Owner, Role::Member])
        ->and(Family::query()->count())->toBeGreaterThan($families->count())
        ->and($user->accounts()->whereNull('family_id')->count())->toBe(3);

    foreach (Family::query()->with(['members', 'accounts'])->get() as $family) {
        $owners = $family->members->filter(fn (User $member): bool => $member->pivot->role === Role::Owner)->values();

        expect($family->members->count())->toBeGreaterThanOrEqual(3)
            ->and($owners->modelKeys())->toBe([$family->owner_id])
            ->and($family->accounts)->toHaveCount(3);
    }

    $transactions = Transaction::query()->with(['user.families', 'account', 'targetAccount', 'category.children'])->get();
    $expectedBalances = $openingBalances;
    $invalid = [];

    foreach ($transactions as $transaction) {
        $isTransfer = $transaction->type === TransactionType::Transfer;
        $accounts = $isTransfer ? [$transaction->account, $transaction->targetAccount] : [$transaction->account];
        $familyIds = $transaction->user->families->modelKeys();

        $isValid = $transaction->currency === $transaction->account->currency
            && $transaction->target_currency === $transaction->targetAccount?->currency
            && $transaction->occurred_at->isPast()
            && collect($accounts)->every(fn (Account $account): bool => $account->isShared()
                ? in_array($account->family_id, $familyIds, true)
                : $account->user_id === $transaction->user_id)
            && ($isTransfer
                ? $transaction->category === null
                : $transaction->category->type->value === $transaction->type->value
                    && $transaction->category->children->isEmpty()
                    && in_array($transaction->category->family_id, [null, $transaction->account->family_id], true));

        if (! $isValid) {
            $invalid[] = $transaction->id;
        }

        $amount = $transaction->amount->raw();
        $expectedBalances[$transaction->account_id] += $transaction->type === TransactionType::Income ? $amount : -$amount;

        if ($isTransfer) {
            $expectedBalances[$transaction->target_account_id] += $transaction->target_amount->raw();
        }
    }

    $balances = Account::query()->get()->mapWithKeys(fn (Account $account): array => [$account->id => $account->balance->raw()]);

    expect($transactions->count())->toBeGreaterThan(1500)
        ->and($invalid)->toBe([])
        ->and($balances->all())->toEqual($expectedBalances)
        ->and($balances->min())->toBeGreaterThanOrEqual(0)
        ->and($families->first()->members->firstWhere('email', 'member@example.com')?->pivot->role)->toBe(Role::Member);

    $this->seed(DatabaseSeeder::class);

    expect(Transaction::query()->count())->toBe($transactions->count())
        ->and(Family::query()->count())->toBe(5);
});
