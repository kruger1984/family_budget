<?php

declare(strict_types=1);

use App\Enums\CategoryType;
use App\Enums\TransactionType;
use App\Exceptions\CategoryChildFamilyException;
use App\Exceptions\CategoryRestoreException;
use App\Exceptions\CategoryTypeException;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use Illuminate\Database\UniqueConstraintViolationException;

it('can be a system or a family category', function (): void {
    $family = Family::factory()->create();

    $systemCategory = Category::factory()->create();
    $familyCategory = Category::factory()->create(['family_id' => $family->id]);

    $this->assertDatabaseHas('categories', [
        'id' => $systemCategory->id,
        'family_id' => null,
    ]);

    $this->assertDatabaseHas('categories', [
        'id' => $familyCategory->id,
        'family_id' => $family->id,
    ]);
});

it('can have subcategories', function (): void {
    $parent = Category::factory()->create(['name' => 'Transport']);
    $child = Category::factory()->create([
        'name' => 'Fuel',
        'parent_id' => $parent->id,
    ]);

    expect($parent->children->contains($child))->toBeTrue()
        ->and($child->parent->id)->toBe($parent->id);
});

it('cannot belong to a different family than its parent', function (): void {
    $parentCategory = Category::factory()->create([
        'name' => 'Transport',
        'family_id' => Family::factory()->create()->id,
    ]);
    $otherFamily = Family::factory()->create();

    expect(fn () => Category::factory()->create([
        'name' => 'Fuel',
        'parent_id' => $parentCategory->id,
        'family_id' => $otherFamily->id,
    ]))->toThrow(CategoryChildFamilyException::class);
});

it('deletes children together with the parent', function (): void {
    $parent = Category::factory()->create(['name' => 'Transport']);
    $child = Category::factory()->create([
        'name' => 'Fuel',
        'parent_id' => $parent->id,
    ]);

    $parent->delete();

    $this->assertSoftDeleted($parent);
    $this->assertSoftDeleted($child);
});

it('restores only the children deleted together with the parent', function (): void {
    $parent = Category::factory()->create();
    [$deletedEarlier, $deletedWithParent] = Category::factory()->count(2)
        ->sequence(['name' => 'Fuel'], ['name' => 'Taxi'])
        ->create(['parent_id' => $parent->id]);

    $deletedEarlier->delete();
    $this->travel(1)->minutes();
    $parent->delete();
    $this->travel(1)->minutes();

    Category::withTrashed()->find($parent->id)->restore();

    $this->assertNotSoftDeleted($parent);
    $this->assertNotSoftDeleted($deletedWithParent);
    $this->assertSoftDeleted($deletedEarlier);
});

it('cannot restore a subcategory while its parent is deleted', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $parent->delete();

    expect(fn () => $child->fresh()->restore())->toThrow(CategoryRestoreException::class);
    $this->assertSoftDeleted($child);
});

it('allows reusing the name of a deleted subcategory but then blocks its restoration', function (): void {
    $parent = Category::factory()->create(['family_id' => Family::factory()->create()->id]);
    $attributes = ['name' => 'Fuel', 'parent_id' => $parent->id, 'family_id' => $parent->family_id];
    $deleted = Category::factory()->create($attributes);
    $deleted->delete();

    $replacement = Category::factory()->create($attributes);

    expect(fn () => $deleted->restore())->toThrow(CategoryRestoreException::class)
        ->and(fn () => Category::factory()->create($attributes))->toThrow(UniqueConstraintViolationException::class);

    $replacement->delete();
    $deleted->fresh()->restore();

    $this->assertNotSoftDeleted($deleted);
});

it('keeps the type of deleted subcategories in line with the parent', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $child->delete();

    $parent->update(['type' => CategoryType::Income]);

    expect($child->fresh()->type)->toBe(CategoryType::Income);

    Transaction::factory()->create(['category_id' => $child->id, 'type' => TransactionType::Income]);

    expect(fn () => $parent->update(['type' => CategoryType::Expense]))->toThrow(CategoryTypeException::class);
});

it('keeps its transactions after deletion', function (): void {
    $category = Category::factory()->create();
    $transaction = Transaction::factory()->create(['category_id' => $category->id]);
    $balance = $transaction->account->balance->raw();

    $category->delete();

    expect($transaction->fresh())->category->id->toBe($category->id)
        ->account->balance->raw()->toBe($balance);

    $category->forceDelete();

    expect($transaction->fresh())->not->toBeNull()->category_id->toBeNull();
});

it('does not change its type while it has transactions of another type', function (): void {
    $category = Category::factory()->create();
    Transaction::factory()->create(['category_id' => $category->id]);

    expect(fn () => $category->update(['type' => CategoryType::Income]))->toThrow(CategoryTypeException::class);
});

it('restores the children even if the parent was deleted twice', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $staleParent = Category::query()->find($parent->id);
    $parent->delete();
    $this->travel(1)->minutes();

    expect($staleParent->delete())->toBeTrue()
        ->and($staleParent->trashed())->toBeTrue();

    $staleParent->restore();

    $this->assertNotSoftDeleted($parent);
    $this->assertNotSoftDeleted($child);
});

it('cannot be restored while its deleted children have the same name', function (): void {
    $family = Family::factory()->create();
    $parent = Category::factory()->create(['family_id' => $family->id]);
    [$fuel, $taxi] = Category::factory()->count(2)
        ->sequence(['name' => 'Fuel'], ['name' => 'Taxi'])
        ->create(['parent_id' => $parent->id, 'family_id' => $family->id]);
    $parent->delete();
    $taxi->fresh()->update(['name' => 'Fuel']);

    expect(fn () => $parent->restore())->toThrow(CategoryRestoreException::class);

    $taxi->fresh()->update(['name' => 'Taxi']);
    $parent->restore();

    $this->assertNotSoftDeleted($fuel);
    $this->assertNotSoftDeleted($taxi);
});
