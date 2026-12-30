<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Accounts\RelationManagers\TransactionsRelationManager;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Filament\Resources\Categories\RelationManagers\ChildrenRelationManager;
use App\Filament\Resources\Families\Pages\EditFamily;
use App\Filament\Resources\Families\Pages\ListFamilies;
use App\Filament\Resources\Families\RelationManagers\AccountsRelationManager;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Models\Account;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->admin);
});

it('filters and restores deleted records', function (string $model, string $listPage, string $editPage): void {
    [$single, $bulk, $fromEditPage] = $model::factory()->count(3)->create()->each->delete();

    Livewire::test($listPage)
        ->assertCanNotSeeTableRecords([$single, $bulk])
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$single, $bulk])
        ->callAction(TestAction::make(RestoreAction::class)->table($single))
        ->selectTableRecords([$bulk->getKey()])
        ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

    Livewire::test($editPage, ['record' => $fromEditPage->getKey()])->callAction(RestoreAction::class);

    $this->assertNotSoftDeleted($single);
    $this->assertNotSoftDeleted($bulk);
    $this->assertNotSoftDeleted($fromEditPage);
})->with([
    'categories' => [Category::class, ListCategories::class, EditCategory::class],
    'accounts' => [Account::class, ListAccounts::class, EditAccount::class],
    'families' => [Family::class, ListFamilies::class, EditFamily::class],
]);

it('restores a subcategory only while its parent exists', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $child->delete();
    $children = fn () => Livewire::test(ChildrenRelationManager::class, [
        'ownerRecord' => $parent->fresh(),
        'pageClass' => EditCategory::class,
    ])->filterTable('trashed', false);

    $parent->delete();
    $children()->assertActionDisabled(TestAction::make(RestoreAction::class)->table($child));
    Livewire::test(EditCategory::class, ['record' => $child->id])->assertActionDisabled(RestoreAction::class);

    $this->travel(1)->minutes();
    $parent->restore();
    $child->delete();
    $children()->callAction(TestAction::make(RestoreAction::class)->table($child));

    $this->assertNotSoftDeleted($child);
});

it('restores a family account from the family page', function (): void {
    $family = Family::factory()->create();
    $account = Account::factory()->create(['user_id' => null, 'family_id' => $family->id]);
    $account->delete();

    Livewire::test(AccountsRelationManager::class, ['ownerRecord' => $family, 'pageClass' => EditFamily::class])
        ->assertCanNotSeeTableRecords([$account])
        ->filterTable('trashed', false)
        ->callAction(TestAction::make(RestoreAction::class)->table($account));

    $this->assertNotSoftDeleted($account);
});

it('keeps the deleted account and category of a transaction but does not offer other deleted ones', function (): void {
    [$account, $otherAccount] = Account::factory()->count(2)->create(['user_id' => $this->admin->id, 'currency' => Currency::UAH]);
    [$category, $otherCategory] = Category::factory()->count(2)->create();
    $transaction = Transaction::factory()->create([
        'user_id' => $this->admin->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
    ]);
    collect([$account, $otherAccount, $category, $otherCategory])->each->delete();

    Livewire::test(EditTransaction::class, ['record' => $transaction->id])
        ->fillForm(['description' => 'Edited'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($transaction->fresh())->description->toBe('Edited')
        ->account_id->toBe($account->id)
        ->category_id->toBe($category->id);

    Livewire::test(EditTransaction::class, ['record' => $transaction->id])
        ->fillForm(['account_id' => $otherAccount->id, 'category_id' => $otherCategory->id])
        ->call('save')
        ->assertHasFormErrors(['account_id', 'category_id']);
});

it('does not show categories of a deleted family as system ones', function (): void {
    $family = Family::factory()->create();
    Category::factory()->create(['family_id' => $family->id]);
    $family->delete();

    Livewire::test(ListCategories::class)->assertSee('Deleted family')->assertDontSee('System');
});

it('restores subcategories with a bulk action even after a repeated bulk deletion', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $parent->delete();
    $this->travel(1)->minutes();

    Livewire::test(ListCategories::class)
        ->filterTable('trashed', true)
        ->selectTableRecords([$parent->id])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->selectTableRecords([$parent->id])
        ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

    $this->assertNotSoftDeleted($parent);
    $this->assertNotSoftDeleted($child);
});

it('does not offer to create records inside a deleted one', function (string $manager, string $page, string $model, array $actions): void {
    $owner = $model::factory()->create();
    $test = fn () => Livewire::test($manager, ['ownerRecord' => $owner->fresh(), 'pageClass' => $page]);

    foreach ($actions as $action) {
        $test()->assertActionVisible(TestAction::make($action)->table());
    }

    $owner->delete();

    foreach ($actions as $action) {
        $test()->assertActionHidden(TestAction::make($action)->table());
    }
})->with([
    'account' => [TransactionsRelationManager::class, EditAccount::class, Account::class, ['expense', 'income', 'transfer']],
    'family' => [AccountsRelationManager::class, EditFamily::class, Family::class, ['create']],
    'category' => [ChildrenRelationManager::class, EditCategory::class, Category::class, ['create']],
]);

it('saves records of a deleted family without changing their family', function (): void {
    $family = Family::factory()->create(['owner_id' => $this->admin->id]);
    $account = Account::factory()->create(['user_id' => null, 'family_id' => $family->id, 'currency' => Currency::UAH]);
    $parent = Category::factory()->create(['family_id' => $family->id]);
    $category = Category::factory()->create(['family_id' => $family->id, 'parent_id' => $parent->id]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->admin->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
    ]);
    $family->delete();

    Livewire::test(EditTransaction::class, ['record' => $transaction->id])
        ->fillForm(['description' => 'Edited'])->call('save')->assertHasNoFormErrors();
    Livewire::test(EditAccount::class, ['record' => $account->id])
        ->fillForm(['name' => 'Edited'])->call('save')->assertHasNoFormErrors();
    Livewire::test(EditCategory::class, ['record' => $category->id])
        ->fillForm(['name' => 'Edited'])->call('save')->assertHasNoFormErrors();

    expect($transaction->fresh())->description->toBe('Edited')->account_id->toBe($account->id)->category_id->toBe($category->id)
        ->and($account->fresh())->name->toBe('Edited')->family_id->toBe($family->id)
        ->and($category->fresh())->name->toBe('Edited')->family_id->toBe($family->id);

    $otherAccount = Account::factory()->create(['user_id' => null, 'family_id' => Family::factory()->create()->id]);

    Livewire::test(EditAccount::class, ['record' => $otherAccount->id])
        ->fillForm(['family_id' => $family->id])->call('save')->assertHasFormErrors(['family_id']);
});
