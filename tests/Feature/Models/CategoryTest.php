<?php

declare(strict_types=1);

use App\Exceptions\CategoryChildFamilyException;
use App\Models\Category;
use App\Models\Family;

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

    $this->assertDatabaseMissing('categories', ['id' => $child->id]);
});
