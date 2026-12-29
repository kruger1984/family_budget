<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Family;
use App\Models\User;

it('attaches a member with a role', function (): void {
    $family = Family::factory()->create();
    $user = User::factory()->create();

    $family->members()->attach($user->id, ['role' => Role::Member]);

    $this->assertDatabaseHas('family_user', [
        'family_id' => $family->id,
        'user_id' => $user->id,
        'role' => Role::Member,
    ]);
});
