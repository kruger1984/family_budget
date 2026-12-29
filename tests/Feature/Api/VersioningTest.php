<?php

declare(strict_types=1);

use App\Models\User;

dataset('versioned routes', [
    'accounts' => ['GET', 'accounts'],
    'categories' => ['GET', 'categories'],
    'families' => ['GET', 'families'],
    'transactions' => ['GET', 'transactions'],
    'profile update' => ['PUT', 'profile'],
    'profile delete' => ['DELETE', 'profile'],
    'invitation create' => ['POST', 'families/1/invitations'],
    'invitation delete' => ['DELETE', 'family-invitations/1'],
    'family join' => ['POST', 'families/join'],
]);

it('serves resources under the v1 prefix', function (string $resource): void {
    $this->actingAs(User::factory()->create(), 'sanctum')
        ->getJson("/api/v1/{$resource}")
        ->assertSuccessful();
})->with(['accounts', 'categories', 'families', 'transactions']);

it('does not serve resources without the v1 prefix', function (string $method, string $uri): void {
    $this->actingAs(User::factory()->create(), 'sanctum')
        ->json($method, "/api/{$uri}")
        ->assertNotFound();
})->with('versioned routes');

it('requires authentication for v1 routes', function (string $method, string $uri): void {
    $this->json($method, "/api/v1/{$uri}")->assertUnauthorized();
})->with('versioned routes');

it('requires authentication for protected auth routes', function (string $method, string $uri): void {
    $this->json($method, "/api/auth/{$uri}")->assertUnauthorized();
})->with([
    'me' => ['GET', 'me'],
    'logout' => ['POST', 'logout'],
]);

it('keeps auth routes unversioned', function (): void {
    $this->actingAs(User::factory()->create(), 'sanctum');

    $this->getJson('/api/auth/me')->assertSuccessful();
    $this->getJson('/api/v1/auth/me')->assertNotFound();
});
