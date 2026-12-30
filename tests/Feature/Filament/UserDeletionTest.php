<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Enums\Role;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Account;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->admin);
    $this->user = User::factory()->create(['name' => 'Olena']);
});

it('deletes and restores users', function (): void {
    Livewire::test(EditUser::class, ['record' => $this->user->id])->callAction(DeleteAction::class);
    $this->assertSoftDeleted($this->user);

    Livewire::test(EditUser::class, ['record' => $this->user->id])->callAction(RestoreAction::class);
    $this->assertNotSoftDeleted($this->user);

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$this->user->id])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertCanNotSeeTableRecords([$this->user])
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$this->user])
        ->selectTableRecords([$this->user->id])
        ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());
    $this->assertNotSoftDeleted($this->user);
});

it('does not create a user with the email of a deleted one', function (): void {
    $this->user->delete();

    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'New', 'email' => $this->user->email, 'password' => 'password', 'password_confirmation' => 'password'])
        ->call('create')
        ->assertHasFormErrors(['email' => 'unique']);
});

it('marks deleted authors and keeps their transactions editable', function (bool $isErased, string $label): void {
    $family = Family::factory()->create(['owner_id' => $this->user->id]);
    $family->members()->attach($this->admin->id, ['role' => Role::Member]);
    $account = Account::factory()->create(['user_id' => null, 'family_id' => $family->id, 'currency' => Currency::UAH]);
    $transaction = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $account->id]);
    $this->user->delete();

    if ($isErased) {
        $this->user->forceDelete();
    }

    Livewire::test(ListTransactions::class)->assertSee($label);
    Livewire::test(EditTransaction::class, ['record' => $transaction->id])
        ->assertSee($label)
        ->fillForm(['description' => 'Edited'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($transaction->fresh())->description->toBe('Edited')
        ->account_id->toBe($account->id)
        ->user_id->toBe($isErased ? null : $this->user->id);
})->with([
    'deleted' => [false, 'Olena (deleted)'],
    'erased' => [true, 'Deleted user'],
]);

it('does not offer deleted users as an author or an account owner', function (): void {
    $account = Account::factory()->create(['user_id' => $this->user->id]);
    $otherAccount = Account::factory()->create(['user_id' => $this->admin->id, 'currency' => Currency::UAH]);
    $transaction = Transaction::factory()->create(['user_id' => $this->admin->id, 'account_id' => $otherAccount->id]);
    $this->user->delete();

    Livewire::test(ListAccounts::class)->assertSee('Olena (deleted)');
    Livewire::test(EditAccount::class, ['record' => $account->id])
        ->fillForm(['name' => 'Edited'])->call('save')->assertHasNoFormErrors();
    Livewire::test(EditAccount::class, ['record' => $otherAccount->id])
        ->fillForm(['user_id' => $this->user->id])->call('save')->assertHasFormErrors(['user_id']);
    Livewire::test(EditTransaction::class, ['record' => $transaction->id])
        ->fillForm(['user_id' => $this->user->id])->call('save')->assertHasFormErrors(['user_id']);
});
