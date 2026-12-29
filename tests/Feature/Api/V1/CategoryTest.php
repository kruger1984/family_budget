<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;

it('lists system categories and current family categories', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    Category::factory()->create(['name' => 'System Food', 'family_id' => null]);

    Category::factory()->create(['name' => 'Family Hobby', 'family_id' => $family->id]);

    Category::factory()->create([
        'name' => 'Other Family Category',
        'family_id' => Family::factory(),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->getJson('/api/v1/categories');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonFragment(['name' => 'System Food'])
        ->assertJsonFragment(['name' => 'Family Hobby'])
        ->assertJsonMissing(['name' => 'Other Family Category']);
});

it('creates a category for the active family', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->postJson('/api/v1/categories', [
            'name' => 'New Family Category',
        ]);

    $response->assertCreated();

    $this->assertDatabaseHas('categories', [
        'name' => 'New Family Category',
        'family_id' => $family->id,
    ]);
});

it('prevents deleting a system category', function (): void {
    $user = User::factory()->create();
    $systemCategory = Category::factory()->create(['family_id' => null]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/categories/$systemCategory->id");

    $response->assertForbidden();
});

it('ensures child category belongs to the same family as parent', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $otherFamily = Family::factory()->create();

    $user->families()->attach([$family->id, $otherFamily->id]);

    $parent = Category::factory()->create(['family_id' => $family->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $otherFamily->id)
        ->postJson('/api/v1/categories', [
            'name' => 'Subcategory',
            'parent_id' => $parent->id,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['parent_id']);
});

it('can show a single category details', function (): void {
    $user = User::factory()->create();
    $category = Category::factory()->create(['family_id' => null]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/categories/{$category->id}")
        ->assertOk()
        ->assertJsonPath('data.name', $category->name);
});

it('can update a family category', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $category = Category::factory()->create(['family_id' => $family->id]);

    $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->putJson("/api/v1/categories/{$category->id}", [
            'name' => 'Updated Name',
        ])
        ->assertOk();

    $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Updated Name']);
});

it('forbids updating system categories', function (): void {
    $user = User::factory()->create();
    $systemCategory = Category::factory()->create(['family_id' => null]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/categories/{$systemCategory->id}", ['name' => 'New Name'])
        ->assertForbidden();
});

it('forbids updating categories of another family', function (): void {
    $user = User::factory()->create();
    $otherFamilyCategory = Category::factory()->create(); // Чужа сім'я

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/categories/{$otherFamilyCategory->id}", ['name' => 'New Name'])
        ->assertForbidden();
});

it('returns the parent color for subcategories without their own color', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $parent = Category::factory()->create(['family_id' => $family->id, 'color' => '#112233']);
    $children = Category::factory()->count(2)->create([
        'family_id' => $family->id,
        'parent_id' => $parent->id,
        'color' => null,
    ]);

    $data = $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->getJson('/api/v1/categories')
        ->assertOk()
        ->json('data');

    $categories = collect($data)->keyBy('id');

    expect($categories[$parent->id]['color'])->toBe('#112233')
        ->and(array_column($categories[$parent->id]['children'], 'color'))->toBe(['#112233', '#112233'])
        ->and($categories[$children[0]->id]['color'])->toBe('#112233')
        ->and($categories[$children[1]->id]['color'])->toBe('#112233');
});

it('returns the parent color when creating, showing and updating a subcategory', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $parent = Category::factory()->create(['family_id' => $family->id, 'color' => '#112233']);
    $newParent = Category::factory()->create(['family_id' => $family->id, 'color' => '#445566']);

    $this->actingAs($user, 'sanctum')->withHeader('X-Family-Id', (string) $family->id);

    $childId = $this->postJson('/api/v1/categories', ['name' => 'Fuel', 'parent_id' => $parent->id])
        ->assertCreated()
        ->assertJsonPath('data.color', '#112233')
        ->json('data.id');

    $this->getJson("/api/v1/categories/{$childId}")
        ->assertOk()
        ->assertJsonPath('data.color', '#112233');

    $this->putJson("/api/v1/categories/{$childId}", ['name' => 'Fuel', 'parent_id' => $newParent->id])
        ->assertOk()
        ->assertJsonPath('data.color', '#445566')
        ->assertJsonPath('data.own_color', null);

    $this->assertDatabaseHas('categories', ['id' => $childId, 'color' => null]);
});

it('keeps the own color of a subcategory', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $parent = Category::factory()->create(['family_id' => $family->id, 'color' => '#112233']);
    $child = Category::factory()->create([
        'family_id' => $family->id,
        'parent_id' => $parent->id,
        'color' => '#445566',
    ]);

    $this->actingAs($user, 'sanctum')
        ->withHeader('X-Family-Id', (string) $family->id)
        ->getJson("/api/v1/categories/{$child->id}")
        ->assertOk()
        ->assertJsonPath('data.color', '#445566')
        ->assertJsonPath('data.own_color', '#445566');
});

it('forbids viewing a root category of another family', function (): void {
    $user = User::factory()->create();
    $otherFamilyCategory = Category::factory()->create(['family_id' => Family::factory()]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/categories/{$otherFamilyCategory->id}")
        ->assertForbidden();
});

it('can show a system subcategory', function (): void {
    $user = User::factory()->create();
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/categories/{$child->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $child->id);
});

it('creates and updates the category type', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);

    $this->actingAs($user, 'sanctum')->withHeader('X-Family-Id', (string) $family->id);

    $this->postJson('/api/v1/categories', ['name' => 'Default'])->assertCreated()->assertJsonPath('data.type', 'expense');
    $this->postJson('/api/v1/categories', ['name' => 'Wrong', 'type' => 'transfer'])->assertJsonValidationErrors(['type']);

    $id = $this->postJson('/api/v1/categories', ['name' => 'Salary', 'type' => 'income'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'income')
        ->json('data.id');

    $childId = $this->postJson('/api/v1/categories', ['name' => 'Bonus', 'parent_id' => $id, 'type' => 'expense'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'income')
        ->json('data.id');

    $this->putJson("/api/v1/categories/{$id}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.type', 'income');
    $this->putJson("/api/v1/categories/{$id}", ['name' => 'Renamed', 'type' => 'expense'])->assertOk()->assertJsonPath('data.type', 'expense');

    $this->assertDatabaseHas('categories', ['id' => $childId, 'type' => 'expense']);
});

it('forbids changing the category type while it has transactions of another type', function (): void {
    $user = User::factory()->create();
    $family = Family::factory()->create();
    $user->families()->attach($family->id);
    $parent = Category::factory()->create(['family_id' => $family->id]);
    $child = Category::factory()->create(['family_id' => $family->id, 'parent_id' => $parent->id]);
    $incomeParent = Category::factory()->income()->create(['family_id' => $family->id]);
    $transaction = Transaction::factory()->create(['category_id' => $child->id]);

    $this->actingAs($user, 'sanctum')->withHeader('X-Family-Id', (string) $family->id);

    $this->putJson("/api/v1/categories/{$parent->id}", ['name' => 'Parent', 'type' => 'income'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type']);
    $this->putJson("/api/v1/categories/{$child->id}", ['name' => 'Child', 'parent_id' => $incomeParent->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['parent_id']);

    $transaction->delete();
    Transaction::factory()->transfer()->create(['category_id' => $child->id]);

    $this->putJson("/api/v1/categories/{$child->id}", ['name' => 'Child', 'parent_id' => $incomeParent->id])
        ->assertOk()
        ->assertJsonPath('data.type', 'income');
});
