<?php

declare(strict_types=1);

use App\Enums\CategoryType;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Livewire\Livewire;

it('changes the category type only without transactions of another type', function (): void {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $category = Category::factory()->create();
    $transaction = Transaction::factory()->create(['category_id' => $category->id]);

    Livewire::test(EditCategory::class, ['record' => $category->id])
        ->fillForm(['type' => CategoryType::Income])
        ->call('save')
        ->assertHasFormErrors(['type']);

    $transaction->delete();

    Livewire::test(EditCategory::class, ['record' => $category->id])
        ->fillForm(['type' => CategoryType::Income])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($category->fresh()->type)->toBe(CategoryType::Income);
});

it('keeps the parent type when a subcategory is edited', function (): void {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $parent = Category::factory()->income()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);

    Livewire::test(EditCategory::class, ['record' => $child->id])
        ->assertFormFieldDisabled('type')
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($child->fresh())->name->toBe('Renamed')->type->toBe(CategoryType::Income);
});

it('allows moving a subcategory only to a parent of the same type', function (): void {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $child = Category::factory()->create(['parent_id' => Category::factory()->create()->id]);
    $sameTypeParent = Category::factory()->create();

    Livewire::test(EditCategory::class, ['record' => $child->id])
        ->fillForm(['parent_id' => Category::factory()->income()->create()->id])
        ->call('save')
        ->assertHasFormErrors(['parent_id']);

    Livewire::test(EditCategory::class, ['record' => $child->id])
        ->fillForm(['parent_id' => $sameTypeParent->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($child->fresh()->parent_id)->toBe($sameTypeParent->id);
});
